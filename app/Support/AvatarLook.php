<?php

namespace App\Support;

/** The custom avatar look. Enums and defaults match the local office (server.py AVATAR_ENUMS / AVATAR_DEFAULT). */
class AvatarLook
{
    public const ENUMS = [
        'skin' => ['#f5d0b5', '#e8b48f', '#c98e64', '#a26a42', '#7a4b2a', '#f1c7a0'],
        'hairStyle' => [0, 1, 2, 3, 4], // short, long, bun, spiky, bald
        'hairColor' => ['#2b2118', '#5a3a22', '#a0622d', '#d9a441', '#8c8c8c', '#b5462f', '#1f2a44', '#e7e1d4'],
        'top' => ['#19a09b', '#14324a', '#7b1e3a', '#3d8bd9', '#e2604f', '#9a5bd1', '#3fa66b', '#e89b2f'],
    ];

    public const BOOLS = ['glasses', 'headphones', 'beard', 'hat'];

    public const DEFAULT = [
        'skin' => '#e8b48f', 'hairStyle' => 0, 'hairColor' => '#2b2118', 'top' => '#7b1e3a',
        'glasses' => true, 'headphones' => false, 'beard' => false, 'hat' => false,
    ];

    /**
     * Unknown keys are dropped, missing ones take the default.
     *
     * @throws \InvalidArgumentException on a bad value
     */
    public static function validate(array $data): array
    {
        $clean = self::DEFAULT;

        foreach (self::ENUMS as $name => $allowed) {
            if (array_key_exists($name, $data)) {
                $v = $data[$name];
                if (! in_array($v, $allowed, true)) {
                    throw new \InvalidArgumentException("Bad value for {$name}");
                }
                $clean[$name] = $v;
            }
        }

        foreach (self::BOOLS as $name) {
            if (array_key_exists($name, $data)) {
                if (! is_bool($data[$name])) {
                    throw new \InvalidArgumentException("Bad value for {$name}");
                }
                $clean[$name] = $data[$name];
            }
        }

        return $clean;
    }

    /** Stored look re-validated, or null when unset or invalid. */
    public static function forFeed(mixed $stored): ?array
    {
        if (! is_array($stored)) {
            return null;
        }
        try {
            return self::validate($stored);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
