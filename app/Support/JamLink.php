<?php

namespace App\Support;

/** Validates and normalises the Spotify Jam / share link the office shows to everyone. */
class JamLink
{
    public const MESSAGE = 'Paste a Spotify Jam link — Jam → Share → Copy link.';

    private const OPEN_PATHS = ['/socialsession/', '/playlist/', '/album/', '/track/'];

    private const ANY_PATH_HOSTS = ['spotify.link', 'spotify.app.link'];

    /** The normalised link, or null when it is not an acceptable Spotify link. */
    public static function normalise(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $url = trim($raw);
        // Printable ASCII only (no spaces, control characters or backslashes), so parse_url cannot be fooled.
        if ($url === '' || strlen($url) > 300 || ! preg_match('/^[\x21-\x7e]+$/', $url) || str_contains($url, '\\')) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $ok = in_array($host, self::ANY_PATH_HOSTS, true)
            || ($host === 'open.spotify.com' && collect(self::OPEN_PATHS)->contains(fn ($p) => str_starts_with($path, $p) && strlen($path) > strlen($p)));

        return $ok ? 'https://'.$host.substr($url, 8 + strlen($parts['host'])) : null;
    }
}
