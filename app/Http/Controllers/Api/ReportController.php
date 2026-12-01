<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Device;
use App\Models\User;
use App\Support\DeskAllocator;
use App\Support\DeviceUsage;
use App\Support\TokenHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    /** Latest startedAt (epoch ms) kept; anything later or odd is stored as null. */
    private const MAX_STARTED_AT = 2147483647000;

    /** Optional string fields and their column sizes: longer values are clipped, never refused. */
    private const CLIPPED = ['id' => 32, 'name' => 200, 'project' => 120];

    /**
     * Clamp one session's optional fields so a single odd value never rejects the whole report:
     * strings are clipped, an unknown kind counts as interactive, a bad startedAt becomes null.
     */
    private function tidy(mixed $s): mixed
    {
        if (! is_array($s)) {
            return $s;
        }
        foreach (self::CLIPPED as $key => $max) {
            if (array_key_exists($key, $s)) {
                $s[$key] = is_string($s[$key]) ? mb_substr($s[$key], 0, $max) : null;
            }
        }
        $s['kind'] = in_array($s['kind'] ?? null, Agent::KINDS, true) ? $s['kind'] : 'interactive';
        $at = $s['startedAt'] ?? null;
        $s['startedAt'] = (is_int($at) || is_float($at)) && $at >= 1 && $at <= self::MAX_STARTED_AT ? (int) $at : null;

        return $s;
    }

    /**
     * Store today's tokens and the backfilled days as token days. Caller holds a transaction and the user lock.
     *
     * @param  array<string, mixed>|null  $usage
     * @param  list<array<string, int|string>>  $history
     */
    private function recordTokenDays(Device $device, ?array $usage, array $history, ?string $machineKey, Carbon $today): void
    {
        $machine = TokenHistory::machineFor($device, $machineKey);
        // A machine key comes straight from the report, so a token that rotates it would add rows forever.
        if (! TokenHistory::mayRecordFor($device->user_id, $machine, TokenHistory::machineFor($device, null))) {
            return;
        }
        if ($machineKey !== null) {
            TokenHistory::adoptNameRows($device->user_id, $device->name, $machine);
        }

        $days = $history;
        $tokens = $usage['tokensToday'] ?? null;
        $todayRow = is_array($tokens) ? DeviceUsage::cleanDay($tokens, $today) : null;
        if ($todayRow !== null) {
            $days[] = $todayRow;
        }
        foreach ($days as $d) {
            TokenHistory::record($device->user_id, $machine, $d['date'], $d, $device->workspace_id);
        }
    }

    public function store(Request $request)
    {
        $device = $request->user();
        abort_unless($device instanceof Device, 403);

        // Claude usage is optional and lenient: a malformed object is ignored, never a 422.
        $rawUsage = $request->input('usage');
        $usage = DeviceUsage::clean($rawUsage);
        $today = now()->setTimezone($device->workspace->timezone);
        $history = is_array($rawUsage) ? DeviceUsage::cleanHistory($rawUsage['history'] ?? null, $today) : [];
        $machineKey = is_array($rawUsage) ? DeviceUsage::cleanMachineKey($rawUsage['machineKey'] ?? null) : null;

        if (is_array($request->input('sessions')) && array_is_list($request->input('sessions'))) {
            $request->merge(['sessions' => array_map($this->tidy(...), $request->input('sessions'))]);
        }

        $sessions = $request->validate([
            'sessions' => ['present', 'list', 'max:200'],
            'sessions.*.sessionId' => ['required', 'string', 'max:100', 'distinct'],
            'sessions.*.id' => ['nullable', 'string', 'max:32'],
            'sessions.*.name' => ['nullable', 'string', 'max:200'],
            'sessions.*.kind' => ['required', Rule::in(Agent::KINDS)],
            'sessions.*.state' => ['required', Rule::in(Agent::STATES)],
            'sessions.*.project' => ['nullable', 'string', 'max:120'],
            'sessions.*.startedAt' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_STARTED_AT],
            'sessions.*.subagents' => ['nullable', 'integer', 'min:0', 'max:50'],
        ])['sessions'];

        DB::transaction(function () use ($device, $sessions, $usage, $history, $machineKey, $today) {
            $now = now();

            // Serialise reports per person: desks are per pod, shared by all their devices.
            User::whereKey($device->user_id)->lockForUpdate()->first();
            $this->recordTokenDays($device, $usage, $history, $machineKey, $today);
            $all = Agent::where('user_id', $device->user_id)->lockForUpdate()->get();

            $reported = [];
            foreach ($sessions as $s) {
                $reported[(string) $s['sessionId']] = true;
            }

            $mine = [];
            foreach ($all->where('device_id', $device->id) as $agent) {
                $mine[(string) $agent->session_id] = $agent;
            }

            // Agents left out of the report go gone in one statement.
            $missing = [];
            foreach ($mine as $sid => $agent) {
                if ($agent->gone_at === null && ! isset($reported[$sid])) {
                    $missing[] = $agent->id;
                    $agent->gone_at = $now;
                }
            }
            if ($missing) {
                Agent::whereIn('id', $missing)->update(['gone_at' => $now]);
            }

            // Allocate in memory: live agents keep desks, then returners reclaim, then newcomers.
            $taken = $all->whereNull('gone_at')->pluck('desk_slot')->map(fn ($v) => (int) $v)->all();
            $slots = [];
            foreach ($sessions as $s) {
                $agent = $mine[(string) $s['sessionId']] ?? null;
                if ($agent && $agent->gone_at === null) {
                    $slots[(string) $s['sessionId']] = $agent->desk_slot;
                }
            }
            foreach ([true, false] as $returning) {
                foreach ($sessions as $s) {
                    $sid = (string) $s['sessionId'];
                    $agent = $mine[$sid] ?? null;
                    if (isset($slots[$sid]) || ($agent !== null) !== $returning) {
                        continue;
                    }
                    $slots[$sid] = DeskAllocator::pick($agent?->desk_slot, $taken);
                    $taken[] = $slots[$sid];
                }
            }

            $stamp = $now->toDateTimeString();
            $rows = [];
            foreach ($sessions as $s) {
                $sid = (string) $s['sessionId'];
                $state = Agent::normaliseState($s['state']);
                $old = $mine[$sid] ?? null;
                $parked = $old?->parked_state;
                $changed = $old === null || $old->state !== $state;
                $finished = in_array($state, Agent::FINISHED, true);
                $wasFinished = $old !== null && in_array($old->state, Agent::FINISHED, true);
                $rows[] = [
                    // Raw upsert: no model events, so the workspace is stamped here.
                    'workspace_id' => $device->workspace_id,
                    'device_id' => $device->id,
                    'user_id' => $device->user_id,
                    'session_id' => $sid,
                    'short_id' => $s['id'] ?? null,
                    'name' => ($s['name'] ?? null) ?: 'Untitled session',
                    'kind' => $s['kind'],
                    'state' => $state,
                    // Auto-wake: a parked agent whose state changed leaves the break room.
                    'parked_state' => $parked === $state ? $parked : null,
                    'state_changed_at' => $changed ? $stamp : ($old->state_changed_at?->toDateTimeString() ?? $stamp),
                    // done_at: stamped only on a real transition into done/stopped (a session first seen already
                    // finished, e.g. right after pairing, is not "done today"), kept across done <-> stopped,
                    // cleared when it works again.
                    'done_at' => ! $finished ? null : ($wasFinished ? $old->done_at?->toDateTimeString() : ($old !== null ? $stamp : null)),
                    'project' => $s['project'] ?? null,
                    'started_at' => isset($s['startedAt']) ? Carbon::createFromTimestampMs($s['startedAt'])->toDateTimeString() : null,
                    'subagents' => $s['subagents'] ?? 0,
                    'desk_slot' => $slots[$sid],
                    'first_seen_at' => $stamp,
                    'gone_at' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
            }
            if ($rows) {
                Agent::upsert($rows, ['device_id', 'session_id'], [
                    'short_id', 'name', 'kind', 'state', 'parked_state', 'state_changed_at', 'done_at', 'project', 'started_at',
                    'subagents', 'desk_slot', 'gone_at', 'updated_at',
                ]);
            }

            $device->forceFill(['last_seen_at' => $now] + ($usage === null ? [] : ['usage' => $usage, 'usage_at' => $now]))->save();
        }, attempts: 3);

        return response()->noContent();
    }
}
