<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OAuthGrantRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Freigabe: Ein Benutzer hat einem Programm (OAuthClient) erlaubt, in
 * seinem Namen auf /mcp zuzugreifen.
 *
 * Sie beginnt als Autorisierungscode, der zehn Minuten gilt und genau einmal
 * eingelöst werden kann. Eingelöst trägt sie ein Zugangstoken (eine Stunde)
 * und ein Erneuerungstoken (90 Tage), das bei jeder Erneuerung durch ein
 * neues ersetzt wird. Gespeichert sind von allem nur SHA-256-Hashes.
 *
 * Wer die Freigabe im Profil zurückzieht, löscht den Datensatz – damit gilt
 * keines der Tokens mehr.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
class OAuthGrant
{
    public const CODE_GUELTIG    = 'PT10M';
    public const ACCESS_GUELTIG  = 'PT1H';
    public const REFRESH_GUELTIG = 'P90D';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: OAuthClient::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthClient $client;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $codeHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $codeExpiresAt = null;

    /** Die Rückleitung, an die der Code ging – beim Einlösen muss dieselbe genannt werden. */
    #[ORM\Column(length: 500)]
    private string $redirectUri;

    /** PKCE: base64url(SHA-256(code_verifier)). */
    #[ORM\Column(length: 128)]
    private string $codeChallenge;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $accessHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $accessExpiresAt = null;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $refreshHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $refreshExpiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(User $user, OAuthClient $client, string $redirectUri, string $codeChallenge, string $code, \DateTimeImmutable $jetzt)
    {
        $this->user          = $user;
        $this->client        = $client;
        $this->redirectUri   = $redirectUri;
        $this->codeChallenge = $codeChallenge;
        $this->codeHash      = self::hash($code);
        $this->codeExpiresAt = $jetzt->add(new \DateInterval(self::CODE_GUELTIG));
        $this->createdAt     = $jetzt;
    }

    public static function hash(string $wert): string
    {
        return \hash('sha256', $wert);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function isCodeGueltig(\DateTimeImmutable $jetzt): bool
    {
        return $this->codeHash !== null && $this->codeExpiresAt !== null && $this->codeExpiresAt > $jetzt;
    }

    /** PKCE mit S256 (RFC 7636): Nur wer den Code angefordert hat, kennt den Verifier. */
    public function passtVerifier(string $verifier): bool
    {
        $erwartet = \rtrim(\strtr(\base64_encode(\hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return \hash_equals($this->codeChallenge, $erwartet);
    }

    /**
     * Löst den Code ein (er gilt danach nicht mehr) oder erneuert die Tokens –
     * beides gibt ein frisches Paar aus; das alte Erneuerungstoken ist damit weg.
     */
    public function neueTokens(string $access, string $refresh, \DateTimeImmutable $jetzt): void
    {
        $this->codeHash         = null;
        $this->codeExpiresAt    = null;
        $this->accessHash       = self::hash($access);
        $this->accessExpiresAt  = $jetzt->add(new \DateInterval(self::ACCESS_GUELTIG));
        $this->refreshHash      = self::hash($refresh);
        $this->refreshExpiresAt = $jetzt->add(new \DateInterval(self::REFRESH_GUELTIG));
        $this->lastUsedAt       = $jetzt;
    }

    public function isAccessGueltig(\DateTimeImmutable $jetzt): bool
    {
        return $this->accessExpiresAt !== null && $this->accessExpiresAt > $jetzt;
    }

    public function isRefreshGueltig(\DateTimeImmutable $jetzt): bool
    {
        return $this->refreshExpiresAt !== null && $this->refreshExpiresAt > $jetzt;
    }

    /** Ist die Freigabe eingelöst – also im Profil als verbundenes Programm zu zeigen? */
    public function isAktiv(): bool
    {
        return $this->refreshHash !== null;
    }

    public function benutzt(\DateTimeImmutable $jetzt): void
    {
        $this->lastUsedAt = $jetzt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}
