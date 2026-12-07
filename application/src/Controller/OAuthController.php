<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use App\Service\OAuth\Rueckleitung;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OAuth 2.1 für den MCP-Zugang – damit sich Freelancer-Pro in Claude als
 * Konnektor eintragen lässt (claude.ai, Claude Desktop, Claude auf dem iPhone).
 * Übernommen aus portal.achim-kraemer.com, dort ist es seit Dezember 2026 im
 * Einsatz.
 *
 * Freelancer-Pro ist dabei beides: der Dienst mit den Daten (/mcp) und die
 * Stelle, die den Zugang erteilt. Der Ablauf, wie ihn die MCP-Spezifikation
 * vorgibt:
 *
 *  1. Claude fragt /mcp ohne Token und bekommt 401 mit dem Verweis auf die
 *     Metadaten (RFC 9728, RFC 8414).
 *  2. Claude trägt sich selbst ein (/oauth/register, RFC 7591).
 *  3. Ein Admin meldet sich an (samt 2FA) und gibt auf /oauth/authorize frei;
 *     Claude bekommt einen Code, abgesichert mit PKCE (S256).
 *  4. Claude tauscht den Code auf /oauth/token gegen Zugangs- und
 *     Erneuerungstoken.
 *
 * Bewusst klein gehalten: nur Autorisierungscode und Erneuerung, nur S256,
 * keine Bereiche (scopes) – der Zugang reicht so weit wie die Werkzeuge
 * des Assistenten.
 */
final class OAuthController extends AbstractController
{
    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly OAuthGrantRepository $grants,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Beschreibt /mcp als geschützten Dienst (RFC 9728). */
    #[Route('/.well-known/oauth-protected-resource{pfad}', name: 'app_oauth_resource_metadata', requirements: ['pfad' => '(/mcp)?'], defaults: ['pfad' => ''], methods: ['GET'])]
    public function resourceMetadata(Request $request): JsonResponse
    {
        $basis = $request->getSchemeAndHttpHost();

        return $this->oeffentlich([
            'resource'                 => $basis.'/mcp',
            'authorization_servers'    => [$basis],
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'Freelancer-Pro',
        ]);
    }

    /** Beschreibt die Stelle, die den Zugang erteilt (RFC 8414). */
    #[Route('/.well-known/oauth-authorization-server', name: 'app_oauth_server_metadata', methods: ['GET'])]
    public function serverMetadata(Request $request): JsonResponse
    {
        $basis = $request->getSchemeAndHttpHost();

        return $this->oeffentlich([
            'issuer'                                => $basis,
            'authorization_endpoint'                => $basis.$this->generateUrl('app_oauth_authorize'),
            'token_endpoint'                        => $basis.$this->generateUrl('app_oauth_token'),
            'registration_endpoint'                 => $basis.$this->generateUrl('app_oauth_register'),
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /** Ein Programm trägt sich ein (Dynamic Client Registration, RFC 7591). */
    #[Route('/oauth/register', name: 'app_oauth_register', methods: ['POST'])]
    public function register(
        Request $request,
        #[Autowire(service: 'limiter.oauth_register')]
        RateLimiterFactoryInterface $limiter,
    ): JsonResponse {
        if (!$limiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            return $this->fehler('slow_down', 'Zu viele Anmeldungen von dieser Adresse.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $daten = \json_decode($request->getContent(), true);

        if (!\is_array($daten)) {
            return $this->fehler('invalid_client_metadata', 'Erwartet wird ein JSON-Objekt.');
        }

        $uris = $daten['redirect_uris'] ?? null;

        if (!\is_array($uris) || $uris === [] || \count($uris) > 10 || !\array_is_list($uris)) {
            return $this->fehler('invalid_redirect_uri', 'redirect_uris fehlt oder ist keine Liste.');
        }

        foreach ($uris as $uri) {
            if (!\is_string($uri) || \strlen($uri) > 500 || !Rueckleitung::istErlaubt($uri)) {
                return $this->fehler('invalid_redirect_uri', 'Erlaubt sind nur Rückleitungen an Claude und an localhost.');
            }
        }

        $grantTypes = $daten['grant_types'] ?? ['authorization_code', 'refresh_token'];

        if (!\is_array($grantTypes) || \array_diff($grantTypes, ['authorization_code', 'refresh_token']) !== []) {
            return $this->fehler('invalid_client_metadata', 'Unterstützt werden nur authorization_code und refresh_token.');
        }

        $methode = $daten['token_endpoint_auth_method'] ?? 'client_secret_basic';

        if (!\in_array($methode, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->fehler('invalid_client_metadata', 'Diese Anmeldeart am Token-Endpunkt gibt es nicht.');
        }

        $name   = \is_string($daten['client_name'] ?? null) ? \mb_substr(\trim($daten['client_name']), 0, 120) : '';
        $client = new OAuthClient(\bin2hex(\random_bytes(16)), $name !== '' ? $name : 'Unbenanntes Programm', $uris);
        $secret = $methode !== 'none' ? \bin2hex(\random_bytes(32)) : null;
        $client->setSecret($secret);

        $this->em->persist($client);
        $this->em->flush();

        $antwort = [
            'client_id'                  => $client->getClientId(),
            'client_id_issued_at'        => $client->getCreatedAt()->getTimestamp(),
            'client_name'                => $client->getName(),
            'redirect_uris'              => $client->getRedirectUris(),
            'grant_types'                => \array_values($grantTypes),
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => $methode,
        ];

        if ($secret !== null) {
            $antwort['client_secret']            = $secret;
            $antwort['client_secret_expires_at'] = 0;
        }

        return $this->oeffentlich($antwort, Response::HTTP_CREATED);
    }

    /**
     * Die Freigabeseite. Ohne Anmeldung leitet die Firewall erst zum Login
     * und danach hierher zurück.
     */
    #[Route('/oauth/authorize', name: 'app_oauth_authorize', methods: ['GET', 'POST'])]
    public function authorize(Request $request): Response
    {
        $p      = $request->isMethod('POST') ? $request->request : $request->query;
        $client = $this->clients->findOneByClientId((string) $p->get('client_id', ''));
        $uri    = (string) $p->get('redirect_uri', '');

        // Solange Programm oder Rückleitung nicht feststehen, wird nirgendwohin
        // geleitet – sonst ließe sich die Seite als offene Weiterleitung missbrauchen.
        if ($client === null) {
            return $this->render('oauth/fehler.html.twig', ['meldung' => 'Dieses Programm ist hier nicht angemeldet.'], new Response(status: Response::HTTP_BAD_REQUEST));
        }

        $passend = \array_filter($client->getRedirectUris(), static fn (string $r) => Rueckleitung::passt($uri, $r));

        if ($passend === []) {
            return $this->render('oauth/fehler.html.twig', ['meldung' => 'Die Rückleitung passt nicht zu diesem Programm.'], new Response(status: Response::HTTP_BAD_REQUEST));
        }

        $state = $p->get('state');
        $state = \is_string($state) ? $state : null;
        $basis = $request->getSchemeAndHttpHost();

        if ($p->get('response_type') !== 'code') {
            return $this->zurueck($uri, ['error' => 'unsupported_response_type'], $state, $basis);
        }

        $challenge = (string) $p->get('code_challenge', '');

        if ($p->get('code_challenge_method') !== 'S256' || \preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            return $this->zurueck($uri, ['error' => 'invalid_request', 'error_description' => 'PKCE mit S256 ist Pflicht.'], $state, $basis);
        }

        $resource = $p->get('resource');

        if ($resource !== null && \rtrim((string) $resource, '/') !== $basis.'/mcp' && \rtrim((string) $resource, '/') !== $basis) {
            return $this->zurueck($uri, ['error' => 'invalid_target'], $state, $basis);
        }

        if ($request->isMethod('GET')) {
            return $this->render('oauth/freigabe.html.twig', [
                'client' => $client,
                'ziel'   => Rueckleitung::ziel($uri),
                'felder' => \array_filter([
                    'client_id'             => $client->getClientId(),
                    'redirect_uri'          => $uri,
                    'response_type'         => 'code',
                    'code_challenge'        => $challenge,
                    'code_challenge_method' => 'S256',
                    'state'                 => $state,
                    'resource'              => \is_string($resource) ? $resource : null,
                ], static fn ($w) => $w !== null),
            ]);
        }

        if (!$this->isCsrfTokenValid('oauth_freigabe', (string) $request->request->get('_token'))) {
            return $this->render('oauth/fehler.html.twig', ['meldung' => 'Die Seite war zu lange offen. Bitte in Claude neu verbinden.'], new Response(status: Response::HTTP_BAD_REQUEST));
        }

        if ($request->request->get('aktion') !== 'erlauben') {
            return $this->zurueck($uri, ['error' => 'access_denied'], $state, $basis);
        }

        /** @var User $user */
        $user  = $this->getUser();
        $jetzt = new \DateTimeImmutable();
        $code  = \bin2hex(\random_bytes(32));

        $this->grants->aufraeumen($jetzt);
        $this->em->persist(new OAuthGrant($user, $client, $uri, $challenge, $code, $jetzt));
        $this->em->flush();

        return $this->zurueck($uri, ['code' => $code], $state, $basis);
    }

    /** Tauscht Code oder Erneuerungstoken gegen ein frisches Tokenpaar. */
    #[Route('/oauth/token', name: 'app_oauth_token', methods: ['POST'])]
    public function token(Request $request): JsonResponse
    {
        $client = $this->anmelden($request);

        if ($client === null) {
            return $this->fehler('invalid_client', 'Programm unbekannt oder Geheimnis falsch.', Response::HTTP_UNAUTHORIZED);
        }

        $jetzt = new \DateTimeImmutable();
        $art   = $request->request->get('grant_type');

        if ($art === 'authorization_code') {
            $grant = $this->grants->findOneByCode((string) $request->request->get('code', ''));

            if (
                $grant === null
                || $grant->getClient() !== $client
                || !$grant->isCodeGueltig($jetzt)
                || $grant->getRedirectUri() !== (string) $request->request->get('redirect_uri', '')
                || !$grant->passtVerifier((string) $request->request->get('code_verifier', ''))
            ) {
                return $this->fehler('invalid_grant', 'Code ungültig, abgelaufen oder schon eingelöst.');
            }
        } elseif ($art === 'refresh_token') {
            $grant = $this->grants->findOneByRefreshToken((string) $request->request->get('refresh_token', ''));

            if ($grant === null || $grant->getClient() !== $client || !$grant->isRefreshGueltig($jetzt)) {
                return $this->fehler('invalid_grant', 'Erneuerungstoken ungültig oder abgelaufen.');
            }
        } else {
            return $this->fehler('unsupported_grant_type', 'Unterstützt werden authorization_code und refresh_token.');
        }

        $access  = \bin2hex(\random_bytes(32));
        $refresh = \bin2hex(\random_bytes(32));
        $grant->neueTokens($access, $refresh, $jetzt);
        $this->em->flush();

        return $this->oeffentlich([
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => 3600,
            'refresh_token' => $refresh,
        ]);
    }

    /**
     * Wer fragt am Token-Endpunkt? Öffentliche Programme nennen nur ihre
     * Kennung (ihr Schutz ist PKCE), vertrauliche zusätzlich ihr Geheimnis –
     * im Formular oder per HTTP Basic.
     */
    private function anmelden(Request $request): ?OAuthClient
    {
        $id     = $request->request->get('client_id');
        $secret = $request->request->get('client_secret');

        if ($request->getUser() !== null) {
            $id     = \urldecode((string) $request->getUser());
            $secret = \urldecode((string) $request->getPassword());
        }

        $client = \is_string($id) ? $this->clients->findOneByClientId($id) : null;

        if ($client === null) {
            return null;
        }

        if ($client->isConfidential() && !(\is_string($secret) && $client->isSecret($secret))) {
            return null;
        }

        return $client;
    }

    /**
     * Zurück zum Programm, mit Ergebnis oder Fehler. "iss" sagt ihm, wer
     * antwortet (RFC 9207) – so kann es eine untergeschobene Antwort erkennen.
     *
     * @param array<string, string> $werte
     */
    private function zurueck(string $uri, array $werte, ?string $state, string $basis): RedirectResponse
    {
        $werte += ['iss' => $basis];

        if ($state !== null) {
            $werte['state'] = $state;
        }

        return new RedirectResponse($uri.(\str_contains($uri, '?') ? '&' : '?').\http_build_query($werte));
    }

    /** @param array<string, mixed> $daten */
    private function oeffentlich(array $daten, int $status = Response::HTTP_OK): JsonResponse
    {
        $antwort = new JsonResponse($daten, $status, ['Cache-Control' => 'no-store']);
        $antwort->setEncodingOptions(\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return $antwort;
    }

    private function fehler(string $code, string $beschreibung, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return $this->oeffentlich(['error' => $code, 'error_description' => $beschreibung], $status);
    }
}
