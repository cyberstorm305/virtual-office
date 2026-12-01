<?php

namespace App\Support;

use App\Models\OfficeSetting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The office's Spotify connection (Authorization Code flow, server side). OfficeSetting `spotify` holds
 * {access_token, refresh_token (both Crypt-encrypted), expires_at, display_name, connected_by, connected_at,
 * needs_reconnect}. Tokens never leave this class: not in logs, not in exception messages, not in the feed.
 * Token writes re-read the row and touch only the token fields, so a slower request can't write stale tokens
 * back or flag a connection that another request has just refreshed.
 */
class Spotify
{
    public const KEY = 'spotify';

    public const SCOPES = 'user-read-currently-playing user-read-playback-state';

    public const AUTHORIZE_URL = 'https://accounts.spotify.com/authorize';

    public const TOKEN_URL = 'https://accounts.spotify.com/api/token';

    public const API_URL = 'https://api.spotify.com/v1';

    public const CALLBACK_PATH = '/admin/music/spotify/callback';

    public static function configured(): bool
    {
        return filled(config('services.spotify.client_id')) && filled(config('services.spotify.client_secret'));
    }

    /** From APP_URL, never the request host (it must match what is registered with Spotify exactly). */
    public static function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').self::CALLBACK_PATH;
    }

    public static function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('services.spotify.client_id'),
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'scope' => self::SCOPES,
            'state' => $state,
            'show_dialog' => 'true',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Exchange the callback code for tokens and store the connection; returns the display name. */
    public static function connect(string $code, User $by): string
    {
        try {
            $tokens = self::tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri()]);
            if (! $tokens->successful() || ! is_string($tokens->json('access_token')) || ! is_string($tokens->json('refresh_token'))) {
                throw new SpotifyException("Spotify didn't accept the sign-in (HTTP {$tokens->status()}). Try connecting again.");
            }
            $access = $tokens->json('access_token');
            $me = Http::withToken($access)->acceptJson()->timeout(5)->get(self::API_URL.'/me');
        } catch (ConnectionException) {
            throw new SpotifyException('Couldn’t reach Spotify. Try again in a minute.');
        }
        if (! $me->successful()) {
            throw new SpotifyException("Couldn't read the Spotify account (HTTP {$me->status()}). Try connecting again.");
        }
        $name = collect([$me->json('display_name'), $me->json('id')])->first(fn ($n) => is_string($n) && trim($n) !== '') ?? 'Spotify user';

        OfficeSetting::put(self::KEY, [
            'access_token' => Crypt::encryptString($access),
            'refresh_token' => Crypt::encryptString($tokens->json('refresh_token')),
            'expires_at' => now()->timestamp + (int) $tokens->json('expires_in', 3600),
            'display_name' => mb_substr(trim($name), 0, 60),
            'connected_by' => $by->id,
            'connected_at' => now()->timestamp,
            'needs_reconnect' => false,
        ], $by);

        return mb_substr(trim($name), 0, 60);
    }

    public static function disconnect(): void
    {
        OfficeSetting::where('key', self::KEY)->delete();
    }

    /**
     * A usable access token, refreshing it when it has expired (or when $refresh is true, after a 401).
     * Null when not connected or when the grant is gone (revoked, or tokens that no longer decrypt), in
     * which case the connection is flagged needs_reconnect. Throws SpotifyException on transient failures.
     */
    public static function accessToken(bool $refresh = false): ?string
    {
        $v = OfficeSetting::get(self::KEY);
        if (! is_array($v) || ($v['needs_reconnect'] ?? false) || ! is_string($v['refresh_token'] ?? null)) {
            return null;
        }
        $sent = $v['refresh_token'];   // the stored ciphertext identifies "this" refresh token
        try {
            $refreshToken = Crypt::decryptString($sent);
            $access = is_string($v['access_token'] ?? null) ? Crypt::decryptString($v['access_token']) : null;
        } catch (DecryptException) {
            self::markReconnect($sent, 'stored tokens no longer decrypt');

            return null;
        }
        if (! $refresh && $access !== null && ($v['expires_at'] ?? 0) > now()->timestamp + 30) {
            return $access;
        }

        try {
            $r = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        } catch (ConnectionException) {
            throw new SpotifyException('Spotify token refresh failed (no connection)');
        }
        if ($r->status() === 400 && $r->json('error') === 'invalid_grant') {
            self::markReconnect($sent, 'refresh token refused (invalid_grant)');

            return null;
        }
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            throw new SpotifyException("Spotify token refresh failed (HTTP {$r->status()})");
        }
        $access = $r->json('access_token');
        $rotated = is_string($r->json('refresh_token')) && $r->json('refresh_token') !== '' ? $r->json('refresh_token') : null;
        self::storeRefreshed($sent, $access, (int) $r->json('expires_in', 3600), $rotated);

        return $access;
    }

    /** What the admin page shows: nothing secret. A connection whose tokens no longer decrypt reads as needing a reconnect. */
    public static function status(): ?array
    {
        $v = OfficeSetting::get(self::KEY);
        if (! is_array($v)) {
            return null;
        }
        $broken = false;
        if (! ($v['needs_reconnect'] ?? false)) {
            try {
                Crypt::decryptString((string) ($v['refresh_token'] ?? ''));
            } catch (DecryptException) {
                $broken = true;
            }
        }

        return [
            'displayName' => (string) ($v['display_name'] ?? ''),
            'connectedBy' => isset($v['connected_by']) ? User::find($v['connected_by'])?->name : null,
            'connectedAt' => isset($v['connected_at']) ? now()->setTimestamp((int) $v['connected_at']) : null,
            'needsReconnect' => $broken || (bool) ($v['needs_reconnect'] ?? false),
        ];
    }

    /** Save a refreshed token, only if the row still holds the refresh token that was used (else someone else refreshed). */
    private static function storeRefreshed(string $sent, string $access, int $expiresIn, ?string $rotated): void
    {
        DB::transaction(function () use ($sent, $access, $expiresIn, $rotated) {
            $row = OfficeSetting::where('key', self::KEY)->lockForUpdate()->first();
            $v = $row?->value;
            if (! is_array($v) || ($v['refresh_token'] ?? null) !== $sent) {
                return;
            }
            $v['access_token'] = Crypt::encryptString($access);
            $v['expires_at'] = now()->timestamp + $expiresIn;
            if ($rotated !== null) {
                $v['refresh_token'] = Crypt::encryptString($rotated);   // Spotify may rotate it
            }
            $row->value = $v;
            $row->save();
        });
    }

    /** Flag needs_reconnect (dropping the tokens), only if the refresh token that failed is still the stored one. */
    private static function markReconnect(string $sent, string $why): void
    {
        $marked = DB::transaction(function () use ($sent) {
            $row = OfficeSetting::where('key', self::KEY)->lockForUpdate()->first();
            $v = $row?->value;
            if (! is_array($v) || ($v['refresh_token'] ?? null) !== $sent) {
                return false;   // replaced (refreshed, reconnected or disconnected) meanwhile: leave it alone
            }
            unset($v['access_token'], $v['refresh_token'], $v['expires_at']);
            $row->value = [...$v, 'needs_reconnect' => true];
            $row->save();

            return true;
        });
        if ($marked) {
            Log::warning("Spotify needs reconnecting: {$why}");
        }
    }

    private static function tokenRequest(array $form): Response
    {
        return Http::asForm()->acceptJson()->timeout(5)
            ->withBasicAuth((string) config('services.spotify.client_id'), (string) config('services.spotify.client_secret'))
            ->post(self::TOKEN_URL, $form);
    }
}
