<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\OAuthGrantRepository;
use App\Service\Mcp\McpServer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Der MCP-Zugang für Claude (Transport "Streamable HTTP"). Jede Anfrage trägt
 * ein Zugangstoken aus OAuth als "Authorization: Bearer" – Claude holt es sich
 * selbst, wenn man Freelancer-Pro als Konnektor einträgt (OAuthController).
 * Die Firewall lässt /mcp durch, geprüft wird hier.
 *
 * Nur POST: Einen Ereignisstrom per GET gibt es nicht, und eine Sitzung, die
 * man per DELETE beenden könnte, auch nicht.
 */
final class McpController extends AbstractController
{
    public function __construct(
        private readonly OAuthGrantRepository $grants,
        private readonly EntityManagerInterface $em,
        private readonly McpServer $server,
    ) {
    }

    #[Route('/mcp', name: 'app_mcp', methods: ['GET', 'POST', 'DELETE'])]
    public function __invoke(Request $request): Response
    {
        // Schutz vor DNS-Rebinding: Eine fremde Webseite im Browser darf den
        // Zugang nicht ansprechen. Claude selbst schickt keinen Origin.
        $origin = $request->headers->get('Origin');

        if ($origin !== null && \parse_url($origin, \PHP_URL_HOST) !== $request->getHost()) {
            return new JsonResponse(['error' => 'Fremder Ursprung.'], Response::HTTP_FORBIDDEN);
        }

        $token = \preg_match('/^Bearer\s+(\S+)$/i', (string) $request->headers->get('Authorization', ''), $m) === 1 ? $m[1] : null;
        $user  = $token !== null ? $this->benutzer($token) : null;

        if ($user === null) {
            // Der Verweis auf die Metadaten sagt Claude, wo es sich per OAuth
            // den Zugang holt (RFC 9728).
            return new JsonResponse(
                ['error' => 'Kein gültiges Token. Freelancer-Pro in Claude als Konnektor verbinden.'],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => \sprintf(
                    'Bearer realm="freelancer", resource_metadata="%s"',
                    $request->getSchemeAndHttpHost().$this->generateUrl('app_oauth_resource_metadata', ['pfad' => '/mcp']),
                )],
            );
        }

        if (!$request->isMethod('POST')) {
            return new Response(null, Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        $antwort = $this->server->beantworten($request->getContent(), $user, $request->getSchemeAndHttpHost());

        if ($antwort === null) {
            return new Response(null, Response::HTTP_ACCEPTED);
        }

        $response = new JsonResponse($antwort);
        $response->headers->set('Cache-Control', 'no-store');
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);

        return $response;
    }

    private function benutzer(string $token): ?User
    {
        $grant = $this->grants->findOneByAccessToken($token);
        $jetzt = new \DateTimeImmutable();

        if ($grant === null || !$grant->isAccessGueltig($jetzt)) {
            return null;
        }

        // Kunden und Rechnungen sehen nur Admins. Wer seit der Freigabe kein
        // Admin mehr ist, kommt auch über Claude nicht mehr hinein.
        if (!\in_array('ROLE_ADMIN', $grant->getUser()->getRoles(), true)) {
            return null;
        }

        // Für die Liste im Profil reicht es auf ein paar Minuten genau –
        // nicht jeder Werkzeugaufruf soll einen Schreibzugriff kosten.
        if ($grant->getLastUsedAt() === null || $grant->getLastUsedAt() < $jetzt->modify('-5 minutes')) {
            $grant->benutzt($jetzt);
            $this->em->flush();
        }

        return $grant->getUser();
    }
}
