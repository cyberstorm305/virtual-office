<?php

namespace App\Support;

use App\Models\Device;

class Presence
{
    public const FRESH_SECONDS = 90;

    public static function isFresh(Device $device): bool
    {
        return $device->last_seen_at !== null
            && $device->last_seen_at->gte(now()->subSeconds(self::FRESH_SECONDS));
    }
}
