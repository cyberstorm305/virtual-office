<?php

namespace App\Support;

use App\Models\PairingCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class PairingCodes
{
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const TTL_MINUTES = 15;

    /** Shown and stored as VO-XXXX-XXXX. The older RVO- prefix is still accepted when typed. */
    public const PREFIX = 'VO';

    /** Issue a new code for the user, invalidating their previous unused codes. */
    public static function generate(User $user): string
    {
        return DB::transaction(fn () => self::issue($user));
    }

    private static function issue(User $user): string
    {
        PairingCode::where('user_id', $user->id)->whereNull('used_at')->delete();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $chars = '';
            for ($i = 0; $i < 8; $i++) {
                $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = self::PREFIX.'-'.substr($chars, 0, 4).'-'.substr($chars, 4);

            try {
                PairingCode::create([
                    'user_id' => $user->id,
                    'code_hash' => self::hash($code),
                    'expires_at' => now()->addMinutes(self::TTL_MINUTES),
                ]);

                return $code;
            } catch (UniqueConstraintViolationException) {
                // astronomically unlikely hash collision; draw again
            }
        }

        throw new \RuntimeException('Could not generate a unique pairing code.');
    }

    /** Loose input ("vo 7f3k 9qpa", "RVO-7F3K-9QPA", "7F3K9QPA") to canonical form, or null if malformed. */
    public static function normalise(string $raw): ?string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
        if (strlen($clean) === 10 && str_starts_with($clean, 'VO')) {
            $clean = substr($clean, 2);
        } elseif (strlen($clean) === 11 && str_starts_with($clean, 'RVO')) {
            $clean = substr($clean, 3);
        }

        if (! preg_match('/^['.self::ALPHABET.']{8}$/', $clean)) {
            return null;
        }

        return self::PREFIX.'-'.substr($clean, 0, 4).'-'.substr($clean, 4);
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
