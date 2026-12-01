<?php

namespace App\Support;

use App\Models\Agent;

class DeskAllocator
{
    /**
     * Pure allocation: the preferred slot if it is not taken, otherwise the lowest free slot.
     *
     * @param  array<int>  $taken  slots held by the person's other live agents
     */
    public static function pick(?int $preferred, array $taken): int
    {
        if ($preferred !== null && ! in_array($preferred, $taken, true)) {
            return $preferred;
        }

        $slot = 0;
        while (in_array($slot, $taken, true)) {
            $slot++;
        }

        return $slot;
    }

    /** DB-backed wrapper: desk for $agent given the person's other live agents (all devices). */
    public static function slotFor(Agent $agent): int
    {
        $taken = Agent::where('user_id', $agent->user_id)
            ->whereNull('gone_at')
            ->when($agent->exists, fn ($q) => $q->whereKeyNot($agent->getKey()))
            ->pluck('desk_slot')
            ->all();

        return self::pick($agent->desk_slot, $taken);
    }
}
