<?php

namespace App\Support;

use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The office DJ's currently playing Spotify track, cached office-wide so a feed poll costs one cache
 * read (one Spotify call per 10 s; 30 s after an error; a 429's Retry-After). Only one request fetches at
 * a time (a cache lock); the others get the last known value. Only safe display fields come out: title,
 * artists, album, art (i.scdn.co only), isPlaying, progressMs, durationMs, trackUrl (open.spotify.com/track
 * only), observedAt (server ms) — plus whether a Spotify account is linked (connected, not needing a reconnect).
 */
class NowPlaying
{
    public const CACHE_KEY = 'office:nowplaying';

    public const LAST_KEY = 'office:nowplaying:last';

    public const LOCK_KEY = 'office:nowplaying:fetch';

    private const WARNED_KEY = 'office:nowplaying:warned';

    public const TTL = 10;

    public const ERROR_TTL = 30;

    private const ART = '~^https://i\.scdn\.co/image/[0-9a-f]{16,80}\z~';

    private const TRACK = '~^https://open\.spotify\.com/track/[A-Za-z0-9]{1,64}\z~';

    /** A cache key for the current workspace: every office has its own DJ. */
    public static function key(string $base): string
    {
        return $base.':'.(app(CurrentWorkspace::class)->id() ?? 'none');
    }

    public static function current(): ?array
    {
        return self::state()['nowPlaying'];
    }

    /** @return array{nowPlaying: ?array, spotify: bool} */
    public static function state(): array
    {
        $hit = self::cached(self::key(self::CACHE_KEY));
        if ($hit !== null) {
            return $hit;
        }
        $fresh = Cache::lock(self::key(self::LOCK_KEY), 25)->get(function () {
            $hit = self::cached(self::key(self::CACHE_KEY));   // another request may have fetched while we waited
            if ($hit !== null) {
                return $hit;
            }
            [$np, $linked, $ttl] = self::fetch();
            $state = ['nowPlaying' => $np, 'spotify' => $linked];
            Cache::put(self::key(self::CACHE_KEY), $state, $ttl);
            Cache::put(self::key(self::LAST_KEY), $state, 300);

            return $state;
        });

        // Lock busy (someone else is fetching): the last known value, or nothing.
        return is_array($fresh) ? $fresh : (self::cached(self::key(self::LAST_KEY)) ?? ['nowPlaying' => null, 'spotify' => false]);
    }

    public static function forget(): void
    {
        Cache::forget(self::key(self::CACHE_KEY));
        Cache::forget(self::key(self::LAST_KEY));
    }

    private static function cached(string $key): ?array
    {
        $v = Cache::get($key);

        return is_array($v) && array_key_exists('nowPlaying', $v) ? ['nowPlaying' => $v['nowPlaying'], 'spotify' => ($v['spotify'] ?? false) === true] : null;
    }

    /** @return array{0: ?array, 1: bool, 2: int} the track, whether an account is linked, and how many seconds to cache it */
    private static function fetch(): array
    {
        if (! Spotify::configured()) {
            return [null, false, self::TTL];
        }
        try {
            $token = Spotify::accessToken();
            if ($token === null) {
                return [null, false, self::TTL];
            }
            $r = self::request($token);
            if ($r->status() === 401) {
                $token = Spotify::accessToken(true);
                if ($token === null) {
                    return [null, false, self::TTL];
                }
                $r = self::request($token);
            }
            if ($r->status() === 429) {
                $retry = (int) $r->header('Retry-After');
                self::warn('rate limited (HTTP 429)');

                return [null, true, $retry > 0 ? min($retry, 3600) : self::ERROR_TTL];
            }
            if ($r->status() === 204) {
                Cache::forget(self::key(self::WARNED_KEY));

                return [null, true, self::TTL];
            }
            if (! $r->successful()) {
                self::warn("HTTP {$r->status()}");

                return [null, true, self::ERROR_TTL];
            }
            Cache::forget(self::key(self::WARNED_KEY));

            $j = $r->json();   // a non-object body (never expected) is treated as "nothing playing"

            return [self::map(is_array($j) ? $j : [], now()->getTimestampMs()), true, self::TTL];
        } catch (SpotifyException|ConnectionException $e) {
            self::warn(class_basename($e));   // never the message: it could echo a request

            return [null, true, self::ERROR_TTL];   // still linked: a transient failure
        }
    }

    private static function request(string $token): Response
    {
        return Http::withToken($token)->acceptJson()->timeout(4)->get(Spotify::API_URL.'/me/player/currently-playing');
    }

    /** Log a failure once until Spotify answers normally again. */
    private static function warn(string $what): void
    {
        if (Cache::add(self::key(self::WARNED_KEY), true, 3600)) {
            Log::warning("Spotify now playing unavailable: {$what}");
        }
    }

    /** Map Spotify's currently-playing JSON to the feed's safe shape (null when nothing is playing). */
    public static function map(array $j, int $observedAt): ?array
    {
        $item = $j['item'] ?? null;
        if (! is_array($item) || ! is_string($item['name'] ?? null) || trim($item['name']) === '') {
            return null;
        }
        $artists = collect(is_array($item['artists'] ?? null) ? $item['artists'] : [])
            ->map(fn ($a) => is_array($a) ? ($a['name'] ?? null) : null)->filter(fn ($n) => is_string($n) && $n !== '')->implode(', ');
        if ($artists === '' && is_string($item['show']['name'] ?? null)) {
            $artists = $item['show']['name'];   // a podcast episode: the show stands in for the artist
        }
        $album = $item['album']['name'] ?? ($item['show']['name'] ?? '');
        $url = $item['external_urls']['spotify'] ?? null;

        return [
            'title' => mb_substr(trim($item['name']), 0, 120),
            'artists' => mb_substr($artists, 0, 120),
            'album' => is_string($album) ? mb_substr($album, 0, 120) : '',
            'art' => self::art($item['album']['images'] ?? ($item['images'] ?? [])),
            'isPlaying' => ($j['is_playing'] ?? false) === true,
            'progressMs' => max(0, (int) ($j['progress_ms'] ?? 0)),
            'durationMs' => max(0, (int) ($item['duration_ms'] ?? 0)),
            'trackUrl' => is_string($url) && preg_match(self::TRACK, $url) ? $url : null,
            'observedAt' => $observedAt,
        ];
    }

    /** The image closest to 300 px wide, only when it is a plain i.scdn.co image URL. */
    private static function art(mixed $images): ?string
    {
        if (! is_array($images)) {
            return null;
        }
        $best = collect($images)->filter(fn ($i) => is_array($i) && is_string($i['url'] ?? null))
            ->sortBy(fn ($i) => is_numeric($i['width'] ?? null) ? abs((int) $i['width'] - 300) : PHP_INT_MAX)->first();

        return $best !== null && preg_match(self::ART, $best['url']) ? $best['url'] : null;
    }
}
