<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Agent extends Model
{
    use BelongsToWorkspace;

    /** Allowed `kind` values (add `cloud` here later). */
    public const KINDS = ['background', 'interactive'];

    /** Allowed incoming `state` values; `working` is an alias for `busy`. */
    public const STATES = ['busy', 'working', 'idle', 'waiting', 'blocked', 'done', 'stopped', 'unknown'];

    /** States that call for a human (counted in `waiting`, notified). */
    public const NEEDS_ATTENTION = ['waiting', 'blocked', 'idle'];

    /** Finished states: entering one stamps `done_at` (shown on the "Done today" board). */
    public const FINISHED = ['done', 'stopped'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'gone_at' => 'datetime',
            'state_changed_at' => 'datetime',
            'done_at' => 'datetime',
            'subagents' => 'integer',
            'desk_slot' => 'integer',
        ];
    }

    /** The single place `working` becomes `busy`. */
    public static function normaliseState(string $state): string
    {
        return $state === 'working' ? 'busy' : $state;
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
