<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Claude als Konnektor: OAuth und der MCP-Zugang unter /mcp.
 *
 * Hier zählt, dass ein Code nur bei dem landet, der ihn angefordert hat, nur
 * einmal gilt und nur mit dem passenden PKCE-Verifier eingelöst wird; dass nur
 * Admins hineinkommen; dass ein getrenntes Programm draußen ist – und dass
 * schreibende Werkzeuge ohne Vorschau ausführen und protokolliert werden.
 */
final class McpTest extends WebTestCase
{
    private const CLAUDE   = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'ein-langer-zufaelliger-verifier-mit-mindestens-dreiundvierzig-zeichen';

    protected function setUp(): void
    {
        @\unlink(self::protokolldatei());
    }

    public function testMetadatenBeschreibenDienstUndAnmeldestelle(): void
    {
        $client = static::createClient();

        $client->request('POST', '/mcp');
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="freelancer", resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"');

        $client->request('GET', '/.well-known/oauth-protected-resource/mcp');
        $dienst = $this->json($client);
        self::assertSame('http://localhost/mcp', $dienst['resource']);
        self::assertSame(['http://localhost'], $dienst['authorization_servers']);

        $client->request('GET', '/.well-known/oauth-authorization-server');
        $stelle = $this->json($client);
        self::assertSame('http://localhost/oauth/authorize', $stelle['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/token', $stelle['token_endpoint']);
        self::assertSame('http://localhost/oauth/register', $stelle['registration_endpoint']);
        self::assertSame(['S256'], $stelle['code_challenge_methods_supported']);
    }

    public function testRegistrierungNimmtNurClaudeUndLocalhost(): void
    {
        $client = static::createClient();

        self::assertArrayHasKey('client_secret', $this->registrieren($client, [self::CLAUDE]));
        self::assertResponseStatusCodeSame(201);

        self::assertArrayNotHasKey('client_secret', $this->registrieren($client, ['http://localhost:33418/callback'], 'none'));
        self::assertResponseStatusCodeSame(201);

        foreach (['https://boese.example/callback', 'http://claude.ai/api/mcp/auth_callback', 'http://localhost.boese.example/cb'] as $uri) {
            self::assertSame('invalid_redirect_uri', $this->registrieren($client, [$uri])['error'], $uri);
            self::assertResponseStatusCodeSame(400);
        }
    }

    public function testDerGanzeAblaufBisZumTrennen(): void
    {
        $client = static::createClient();
        $prog   = $this->registrieren($client, [self::CLAUDE], 'client_secret_post');

        // Ohne Anmeldung geht es erst zum Login.
        $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id']));
        self::assertResponseRedirects('http://localhost/login');

        $client->loginUser($this->benutzer('mcp-admin@example.com', 'ROLE_ADMIN'));
        $crawler = $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id']));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zugang freigeben');

        $client->submit($crawler->selectButton('Erlauben')->form());
        $ziel = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CLAUDE.'?', $ziel);
        \parse_str((string) \parse_url($ziel, \PHP_URL_QUERY), $werte);
        self::assertSame('zustand-123', $werte['state']);
        self::assertSame('http://localhost', $werte['iss']);

        $code = ['grant_type' => 'authorization_code', 'code' => $werte['code'], 'redirect_uri' => self::CLAUDE];

        // Mit falschem Verifier ist der Code nichts wert …
        $this->tauschen($client, $prog, $code + ['code_verifier' => \str_repeat('falsch-', 7)]);
        self::assertResponseStatusCodeSame(400);

        // … mit dem richtigen gibt es Tokens – aber nur einmal.
        $tokens = $this->tauschen($client, $prog, $code + ['code_verifier' => self::VERIFIER]);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame('invalid_grant', $this->tauschen($client, $prog, $code + ['code_verifier' => self::VERIFIER])['error']);

        self::assertSame(200, $this->ping($client, $tokens['access_token']));

        // Erneuern gibt ein neues Paar; das alte gilt danach nicht mehr.
        $neu = $this->tauschen($client, $prog, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
        self::assertSame(200, $this->ping($client, $neu['access_token']));
        self::assertSame(401, $this->ping($client, $tokens['access_token']));

        // Im Profil steht das Programm und lässt sich trennen.
        $crawler = $client->request('GET', '/profile');
        self::assertSelectorTextContains('body', 'Claude');
        $client->submit($crawler->selectButton('Trennen')->form());
        self::assertSame(401, $this->ping($client, $neu['access_token']));
        self::assertSame('invalid_grant', $this->tauschen($client, $prog, ['grant_type' => 'refresh_token', 'refresh_token' => $neu['refresh_token']])['error']);
    }

    public function testNurAdminsDuerfenFreigeben(): void
    {
        $client = static::createClient();
        $prog   = $this->registrieren($client, [self::CLAUDE]);
        $client->loginUser($this->benutzer('mcp-user@example.com', 'ROLE_USER'));

        $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id']));
        self::assertResponseStatusCodeSame(403);
    }

    public function testWerZurueckgestuftIstKommtNichtMehrHinein(): void
    {
        $client = static::createClient();
        $admin  = $this->benutzer('mcp-admin@example.com', 'ROLE_ADMIN');
        $token  = $this->verbinden($client, $admin);
        self::assertSame(200, $this->ping($client, $token));

        $admin = $this->em()->getRepository(User::class)->findOneBy(['email' => 'mcp-admin@example.com']);
        $admin->setRoles(['ROLE_USER']);
        $this->em()->flush();

        self::assertSame(401, $this->ping($client, $token));
    }

    public function testFalscheRueckleitungFuehrtNirgendwohin(): void
    {
        $client = static::createClient();
        $prog   = $this->registrieren($client, [self::CLAUDE]);
        $client->loginUser($this->benutzer('mcp-admin@example.com', 'ROLE_ADMIN'));

        $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id'], ['redirect_uri' => 'https://boese.example/cb']));
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($client->getResponse()->headers->has('Location'));

        $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id'], ['code_challenge_method' => 'plain']));
        self::assertStringContainsString('error=invalid_request', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testInitialisierenUndWerkzeuge(): void
    {
        $client = static::createClient();
        $token  = $this->verbinden($client, $this->benutzer('mcp-admin@example.com', 'ROLE_ADMIN'));

        $antwort = $this->rufen($client, $token, 'initialize', ['protocolVersion' => '2025-06-18']);
        self::assertSame('2025-06-18', $antwort['result']['protocolVersion']);
        self::assertStringContainsString('http://localhost/admin/project/12', $antwort['result']['instructions']);

        $this->senden($client, $token, '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        self::assertResponseStatusCodeSame(202);

        $werkzeuge = \array_column($this->rufen($client, $token, 'tools/list')['result']['tools'], null, 'name');
        self::assertTrue($werkzeuge['suchen']['annotations']['readOnlyHint']);
        self::assertFalse($werkzeuge['aufgabe_anlegen']['annotations']['readOnlyHint']);
        self::assertArrayHasKey('rechnung_status', $werkzeuge);
    }

    public function testSchreibenFuehrtAusUndProtokolliert(): void
    {
        $client  = static::createClient();
        $token   = $this->verbinden($client, $this->benutzer('mcp-admin@example.com', 'ROLE_ADMIN'));
        $projekt = $this->projekt();

        $antwort = $this->rufen($client, $token, 'tools/call', ['name' => 'aufgabe_anlegen', 'arguments' => ['projekt_id' => $projekt->getId(), 'name' => 'MCP-Aufgabe', 'stunden' => 2]]);
        self::assertFalse($antwort['result']['isError']);
        $ergebnis = \json_decode($antwort['result']['content'][0]['text'], true);
        self::assertStringStartsWith('http://localhost/admin/task/', $ergebnis['link']);

        $this->em()->clear();
        $aufgabe = $this->em()->getRepository(Task::class)->findOneBy(['name' => 'MCP-Aufgabe']);
        self::assertNotNull($aufgabe);
        self::assertSame('2.00', $aufgabe->getHours());

        // Abgewiesenes geht als Werkzeugfehler zurück, damit Claude berichtigen kann.
        $antwort = $this->rufen($client, $token, 'tools/call', ['name' => 'aufgabe_anlegen', 'arguments' => ['projekt_id' => 999999, 'name' => 'X']]);
        self::assertTrue($antwort['result']['isError']);

        $protokoll = (string) \file_get_contents(self::protokolldatei());
        self::assertStringContainsString("mcp-admin@example.com\taufgabe_anlegen\tok", $protokoll);
        self::assertStringContainsString("aufgabe_anlegen\tabgewiesen", $protokoll);

        $antwort = $this->rufen($client, $token, 'tools/call', ['name' => 'gibt_es_nicht']);
        self::assertSame(-32602, $antwort['error']['code']);
    }

    /** Registriert Claude, gibt frei und tauscht den Code – zurück kommt das Zugangstoken. */
    private function verbinden(KernelBrowser $client, User $user): string
    {
        $prog = $this->registrieren($client, [self::CLAUDE], 'none');
        $client->loginUser($user);

        $crawler = $client->request('GET', '/oauth/authorize?'.$this->anfrage($prog['client_id']));
        $client->submit($crawler->selectButton('Erlauben')->form());
        \parse_str((string) \parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $werte);

        return $this->tauschen($client, $prog, ['grant_type' => 'authorization_code', 'code' => $werte['code'], 'redirect_uri' => self::CLAUDE, 'code_verifier' => self::VERIFIER])['access_token'];
    }

    /**
     * @param list<string> $uris
     *
     * @return array<string, mixed>
     */
    private function registrieren(KernelBrowser $client, array $uris, ?string $methode = null): array
    {
        $daten = ['client_name' => 'Claude', 'redirect_uris' => $uris];

        if ($methode !== null) {
            $daten['token_endpoint_auth_method'] = $methode;
        }

        $client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: (string) \json_encode($daten));

        return $this->json($client);
    }

    /** @param array<string, string> $ueberschreiben */
    private function anfrage(string $clientId, array $ueberschreiben = []): string
    {
        $challenge = \rtrim(\strtr(\base64_encode(\hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');

        return \http_build_query($ueberschreiben + [
            'response_type'         => 'code',
            'client_id'             => $clientId,
            'redirect_uri'          => self::CLAUDE,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'state'                 => 'zustand-123',
            'resource'              => 'http://localhost/mcp',
        ]);
    }

    /**
     * @param array<string, mixed>  $prog
     * @param array<string, string> $felder
     *
     * @return array<string, mixed>
     */
    private function tauschen(KernelBrowser $client, array $prog, array $felder): array
    {
        $client->request('POST', '/oauth/token', $felder + ['client_id' => $prog['client_id'], 'client_secret' => $prog['client_secret'] ?? '']);

        return $this->json($client);
    }

    private function ping(KernelBrowser $client, string $token): int
    {
        $this->senden($client, $token, '{"jsonrpc":"2.0","id":1,"method":"ping"}');

        return $client->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rufen(KernelBrowser $client, string $token, string $methode, array $params = []): array
    {
        $this->senden($client, $token, (string) \json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $methode, 'params' => (object) $params]));
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    private function senden(KernelBrowser $client, string $token, string $rumpf): void
    {
        $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: $rumpf);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return \json_decode((string) $client->getResponse()->getContent(), true, 64, \JSON_THROW_ON_ERROR);
    }

    private function benutzer(string $email, string $rolle): User
    {
        $user = (new User())->setEmail($email)->setRoles([$rolle])->setPassword('x');
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function projekt(): Project
    {
        $kunde = (new Customer())->setFirstname('Max')->setLastname('Mustermann')->setEmail('mcp-kunde@example.com');
        $this->em()->persist($kunde);

        $projekt = (new Project())->setCustomer($kunde)->setName('MCP-Projekt');
        $this->em()->persist($projekt);
        $this->em()->flush();

        return $projekt;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private static function protokolldatei(): string
    {
        return \dirname(__DIR__, 2).'/var/test-log/mcp.log';
    }
}
