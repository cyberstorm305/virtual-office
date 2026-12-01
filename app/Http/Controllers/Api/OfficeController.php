<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\OfficeSetting;
use App\Models\User;
use App\Support\AvatarLook;
use App\Support\DeviceUsage;
use App\Support\NowPlaying;
use App\Support\Presence;
use App\Support\TokenHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $me = $request->user()->id;
        $workspace = $request->user()->workspace;

        // Constant query count: users + company + devices, live agents, then today's finished agents.
        $users = User::with(['company', 'devices'])->orderBy('created_at')->orderBy('id')->get();
        $agents = Agent::whereNull('gone_at')->orderBy('id')->get();
        $startOfDay = now()->setTimezone($workspace->timezone)->startOfDay()->setTimezone(config('app.timezone'));
        $done = Agent::where('done_at', '>=', $startOfDay)->orderByDesc('done_at')->orderByDesc('id')->limit(50)->get();

        $freshDevice = [];
        foreach ($users as $user) {
            foreach ($user->devices as $device) {
                $freshDevice[$device->id] = Presence::isFresh($device);
            }
        }

        $counts = [];
        $feed = [];
        foreach ($agents as $agent) {
            $offline = ! ($freshDevice[$agent->device_id] ?? false);
            $parked = $agent->parked_state !== null;
            $mine = $agent->user_id === $me;

            $counts[$agent->user_id]['agents'] = ($counts[$agent->user_id]['agents'] ?? 0) + 1;
            if (! $offline && ! $parked && in_array($agent->state, Agent::NEEDS_ATTENTION, true)) {
                $counts[$agent->user_id]['waiting'] = ($counts[$agent->user_id]['waiting'] ?? 0) + 1;
            }

            $row = [
                'key' => "a{$agent->id}",
                'ownerId' => $agent->user_id,
                'name' => $agent->name,
                'kind' => $agent->kind,
                'state' => $agent->state,
                'project' => $agent->project,
                'desk' => $agent->desk_slot,
                'subagents' => $agent->subagents,
                'offline' => $offline,
                'parked' => $parked,
                'mine' => $mine,
                // Server clock (ms): the page corrects for client skew with the top-level `now`.
                'stateSince' => ($agent->state_changed_at ?? $agent->first_seen_at)?->getTimestampMs(),
                'startedAt' => ($agent->started_at ?? $agent->first_seen_at)?->getTimestampMs(),
            ];
            if ($mine) {
                $row['id'] = $agent->id;
                $row['shortId'] = $agent->short_id;
                $row['sessionId'] = $agent->session_id;
            }
            $feed[] = $row;
        }

        $now = now();
        $people = [];
        foreach ($users->values() as $i => $user) {
            $tokens = DeviceUsage::tokensToday($user->devices, $now);
            $plan = DeviceUsage::latestPlan($user->devices, $now);
            $people[] = [
                'id' => $user->id,
                'name' => $user->name,
                'online' => $user->devices->contains(fn ($d) => $freshDevice[$d->id]),
                'order' => $i,
                'agents' => $counts[$user->id]['agents'] ?? 0,
                'waiting' => $counts[$user->id]['waiting'] ?? 0,
                'avatar' => AvatarLook::forFeed($user->avatar),
                'usage' => $tokens === null && $plan === null ? null : ['tokensToday' => $tokens, 'plan' => $plan],
                'company' => [
                    'slug' => $user->company->slug,
                    'name' => $user->company->name,
                    'accent' => $user->company->accent,
                ],
            ];
        }

        $doneToday = $done->map(fn (Agent $a) => [
            'ownerId' => $a->user_id,
            'name' => $a->name,
            'project' => $a->project,
            'durationMs' => max(0, $a->done_at->getTimestampMs() - ($a->started_at ?? $a->first_seen_at ?? $a->done_at)->getTimestampMs()),
            'doneAt' => $a->done_at->getTimestampMs(),
        ])->all();

        // The whole office: today's tokens and, when everyone shares one Claude plan, that plan's latest reading.
        $allDevices = $users->flatMap->devices;
        $shared = $workspace->shared_plan;
        $overallPlan = $shared ? DeviceUsage::teamPlan($allDevices, $now) : null;
        $usageOverall = [
            'tokensToday' => DeviceUsage::tokensToday($allDevices, $now),
            'plan' => $overallPlan === null ? null : $overallPlan[0] + [
                'observedBy' => explode(' ', trim((string) $users->firstWhere('id', $overallPlan[1]->user_id)?->name))[0],
            ],
        ];

        // The office Jam link: one query (the setter's name comes from the users already loaded).
        $musicRow = OfficeSetting::row('music');
        // Now playing: one office-wide cache read per poll (Spotify is called at most every 10 s, behind the cache).
        ['nowPlaying' => $nowPlaying, 'spotify' => $spotify] = NowPlaying::state();
        $music = isset($musicRow?->value['url']) ? [
            'url' => $musicRow->value['url'],
            'label' => $musicRow->value['label'] ?? '',
            'setBy' => $musicRow->updated_by ? explode(' ', trim((string) $users->firstWhere('id', $musicRow->updated_by)?->name))[0] ?: null : null,
            'setAt' => $musicRow->updated_at?->getTimestampMs(),
            'nowPlaying' => $nowPlaying,
            'spotify' => $spotify,
        ] : ($nowPlaying ? ['url' => null, 'label' => '', 'setBy' => null, 'setAt' => null, 'nowPlaying' => $nowPlaying, 'spotify' => $spotify] : null);

        $extra = TokenHistory::leaderboardEnabled() ? ['leaderboard' => TokenHistory::feedLeaderboard($workspace)] : [];

        return response()->json($extra + [
            'music' => $music,
            'me' => $me, 'now' => $now->getTimestampMs(), 'people' => $people, 'agents' => $feed, 'doneToday' => $doneToday,
            'sharedPlan' => $shared, 'usageOverall' => $usageOverall,
        ]);
    }
}
