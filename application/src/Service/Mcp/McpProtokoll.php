<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hält fest, was über den MCP-Zugang geändert wurde und woran ein Werkzeug
 * gescheitert ist – eine Zeile je Ereignis in var/log/mcp.log.
 *
 * Was Claude anlegt, ändert oder löscht, soll sich hinterher nachvollziehen
 * lassen, auch wenn niemand dabei zugesehen hat. Die Eingaben stehen mit
 * drin: Es sind Titel und Zeiten, die der Benutzer selbst so wollte.
 */
final class McpProtokoll
{
    public function __construct(
        #[Autowire('%app.mcp_log%')]
        private readonly string $datei,
    ) {
    }

    /** @param array<string, mixed> $eingabe */
    public function geaendert(User $user, string $werkzeug, array $eingabe, string $ergebnis): void
    {
        $this->schreiben($user, $werkzeug, 'ok', \json_encode($eingabe, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}', $ergebnis);
    }

    /** @param array<string, mixed> $eingabe */
    public function abgewiesen(User $user, string $werkzeug, array $eingabe, string $grund): void
    {
        $this->schreiben($user, $werkzeug, 'abgewiesen', \json_encode($eingabe, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}', $grund);
    }

    public function gescheitert(User $user, string $werkzeug, \Throwable $fehler): void
    {
        $this->schreiben(
            $user,
            $werkzeug,
            'FEHLER',
            $fehler::class,
            $fehler->getMessage().' in '.$fehler->getFile().':'.$fehler->getLine(),
        );
    }

    private function schreiben(User $user, string $werkzeug, string $art, string $eingabe, string $text): void
    {
        $zeile = \sprintf(
            "%s\t%s\t%s\t%s\t%s\t%s\n",
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            (string) $user->getEmail(),
            $werkzeug,
            $art,
            $eingabe,
            \str_replace(["\r", "\n", "\t"], ' ', $text),
        );

        $verzeichnis = \dirname($this->datei);

        if (!\is_dir($verzeichnis)) {
            @\mkdir($verzeichnis, 0o775, true);
        }

        // Ein Protokoll, das nicht geschrieben werden kann, darf die Änderung
        // selbst nicht verhindern – sie ist zu diesem Zeitpunkt schon passiert.
        @\file_put_contents($this->datei, $zeile, \FILE_APPEND | \LOCK_EX);
    }
}
