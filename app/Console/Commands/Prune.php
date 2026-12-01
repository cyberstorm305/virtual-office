<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Device;
use App\Models\Invitation;
use App\Models\PairingCode;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

class Prune extends Command
{
    protected $signature = 'office:prune';

    protected $description = 'Delete stale agents, expired invitations and used or expired pairing codes';

    public function handle(CurrentWorkspace $workspace): int
    {
        // Housekeeping runs over every workspace at once.
        return $workspace->acrossAll(fn () => $this->prune());
    }

    private function prune(): int
    {
        $gone = Agent::where('gone_at', '<', now()->subHours(24))->delete();

        $silent = Agent::whereIn(
            'device_id',
            Device::where('last_seen_at', '<', now()->subDays(7))->select('id'),
        )->delete();

        $codes = PairingCode::where('used_at', '<', now()->subDay())
            ->orWhere('expires_at', '<', now()->subDay())
            ->delete();

        $invites = Invitation::where('expires_at', '<', now()->subDay())->whereNull('accepted_at')->delete();

        $this->info("Pruned $gone gone and $silent silent-device agents, $codes pairing codes, $invites invitations.");

        return self::SUCCESS;
    }
}
