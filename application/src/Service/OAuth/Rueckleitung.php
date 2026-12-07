<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * Wohin Freelancer-Pro einen Autorisierungscode schicken darf.
 *
 * Die Registrierung ist offen – jedes Programm kann sich eintragen. Gefährlich
 * wäre das, wenn es dabei eine eigene Adresse als Rückleitung angeben könnte:
 * Ein Link auf die Freigabeseite, ein unbedachter Klick, und der Code läge
 * bei einem Fremden. Deshalb gibt es nur zwei Ziele:
 *
 *  - Claude (claude.ai und claude.com) für Konnektoren im Browser, in der
 *    Desktop-App und auf dem iPhone,
 *  - der eigene Rechner (localhost) für Claude Code und andere Programme
 *    dort. Wie RFC 8252 es für solche Programme vorsieht, darf der Port beim
 *    Anfordern ein anderer sein als bei der Registrierung.
 */
final class Rueckleitung
{
    private const CLAUDE = [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ];

    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public static function istErlaubt(string $uri): bool
    {
        return \in_array($uri, self::CLAUDE, true) || self::istLoopback($uri);
    }

    /** Passt die angeforderte Rückleitung zu einer der registrierten? */
    public static function passt(string $angefordert, string $registriert): bool
    {
        if ($angefordert === $registriert) {
            return true;
        }

        return self::istLoopback($angefordert)
            && self::istLoopback($registriert)
            && self::ohnePort($angefordert) === self::ohnePort($registriert);
    }

    /**
     * Ein Name für die Freigabeseite: wohin der Code geht, so dass man es
     * auf einen Blick sieht.
     */
    public static function ziel(string $uri): string
    {
        return self::istLoopback($uri) ? 'ein Programm auf diesem Rechner' : (string) \parse_url($uri, \PHP_URL_HOST);
    }

    private static function istLoopback(string $uri): bool
    {
        $teile = \parse_url($uri);

        return \is_array($teile)
            && ($teile['scheme'] ?? null) === 'http'
            && \in_array($teile['host'] ?? null, self::LOOPBACK, true)
            && !isset($teile['user'])
            && !isset($teile['pass'])
            && !isset($teile['fragment']);
    }

    private static function ohnePort(string $uri): string
    {
        $teile = \parse_url($uri) ?: [];

        return ($teile['host'] ?? '').($teile['path'] ?? '').(isset($teile['query']) ? '?'.$teile['query'] : '');
    }
}
