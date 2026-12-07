<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OAuthClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Programm, das sich bei Freelancer-Pro per OAuth anmelden darf – etwa Claude
 * als Konnektor. Es trägt sich selbst ein (Dynamic Client Registration,
 * RFC 7591); Zugriff auf Daten bekommt es erst, wenn ein Benutzer es auf der
 * Freigabeseite zulässt.
 *
 * Damit niemand über eine eingetragene Rückleitung Codes abgreift, nimmt
 * die Registrierung nur Rückleitungen an Claude und an den eigenen Rechner an
 * (Rueckleitung).
 */
#[ORM\Entity(repositoryClass: OAuthClientRepository::class)]
#[ORM\Table(name: 'oauth_client')]
class OAuthClient
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Die öffentliche Kennung, die das Programm bei jeder Anfrage nennt. */
    #[ORM\Column(length: 64, unique: true)]
    private string $clientId;

    /** SHA-256 des Geheimnisses – null bei öffentlichen Programmen, die nur PKCE haben. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $secretHash = null;

    #[ORM\Column(length: 120)]
    private string $name;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $redirectUris;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $redirectUris */
    public function __construct(string $clientId, string $name, array $redirectUris)
    {
        $this->clientId     = $clientId;
        $this->name         = $name;
        $this->redirectUris = $redirectUris;
        $this->createdAt    = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function isConfidential(): bool
    {
        return $this->secretHash !== null;
    }

    public function setSecret(?string $secret): static
    {
        $this->secretHash = $secret !== null ? \hash('sha256', $secret) : null;

        return $this;
    }

    public function isSecret(string $secret): bool
    {
        return $this->secretHash !== null && \hash_equals($this->secretHash, \hash('sha256', $secret));
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
