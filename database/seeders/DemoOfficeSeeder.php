<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Company;
use App\Models\Device;
use App\Models\OfficeSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Support\NowPlaying;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use RuntimeException;

/**
 * A demo office for local screenshots: 3 people (one in Globex, one with a custom avatar, one
 * whose Mac went quiet), agents in every state, a lead with 3 subagents and a parked agent, a
 * stuck agent (waiting 25 min), a slow one (busy 3.5 h) and two agents finished today (one gone).
 * Claude usage: Dana's Mac has tokens and a plan reading (5h 78 %, weekly 61 %), Priya's tokens
 * only, Tom's (quiet Mac) a smaller token count.
 * The office Jam and a fake Spotify "now playing" (seeded into the cache) are on unless DEMO_NO_JAM /
 * DEMO_NO_NOWPLAYING is set.
 * Re-running it replaces the demo. Sign in locally with GET /demo-login (registered only when
 * the app environment is local).
 */
class DemoOfficeSeeder extends Seeder
{
    public const LOGIN_EMAIL = 'director@example.test';

    public function run(): void
    {
        if (! app()->isLocal()) {
            throw new RuntimeException('DemoOfficeSeeder only runs in the local environment.');
        }

        // The demo fills the install's first office (created by the workspaces migration).
        app(CurrentWorkspace::class)->set(Workspace::orderBy('id')->firstOrFail());

        $home = Company::orderBy('id')->firstOrFail();
        $globex = Company::firstOrCreate(['slug' => 'globex'], ['name' => 'Globex', 'accent' => '#6590a3']);

        $dana = $this->person(self::LOGIN_EMAIL, 'Dana Reyes', $home, [
            'skin' => '#c98e64', 'hairStyle' => 2, 'hairColor' => '#b5462f', 'top' => '#19a09b',
            'glasses' => true, 'headphones' => false, 'beard' => false, 'hat' => false,
        ]);
        // The office Jam (set `DEMO_NO_JAM=1` to leave it off for screenshots).
        if (! env('DEMO_NO_JAM')) {
            OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => 'Friday focus'], $dana);
        } else {
            OfficeSetting::where('key', 'music')->delete();
        }
        // A fake "now playing" straight into the office cache (no Spotify connection, no API call);
        // set `DEMO_NO_NOWPLAYING=1` to leave it off. The art URL is shaped like Spotify's CDN but made up.
        if (! env('DEMO_NO_NOWPLAYING')) {
            Cache::put(NowPlaying::CACHE_KEY, ['spotify' => true, 'nowPlaying' => [
                'title' => 'Midnight City', 'artists' => 'M83', 'album' => 'Hurry Up, We’re Dreaming',
                'art' => 'https://i.scdn.co/image/ab67616d00001e02000000000000000000000000',
                'isPlaying' => true, 'progressMs' => 83_000, 'durationMs' => 243_000,
                'trackUrl' => 'https://open.spotify.com/track/6GyFP1nfCDB8lbD2bG0Hq9', 'observedAt' => now()->getTimestampMs(),
            ]], now()->addDay());
        } else {
            Cache::forget(NowPlaying::CACHE_KEY);
        }

        $priya = $this->person('priya@example.test', 'Priya Shah', $globex);
        $tom = $this->person('tom@example.test', 'Tom Becker', $home);

        // Online Macs report "in the future" so the demo stays live while you look at it;
        // Tom's Mac went quiet two hours ago, so he is away and his agents are offline.
        $this->agents($this->device($dana, 'Dana’s MacBook Pro', now()->addYear(), $this->usage(812_000, 41_500, 1_402_000, 96_000, [
            'fiveHourPct' => 78.0, 'fiveHourResetsAt' => now()->addMinutes(95)->timestamp,
            'sevenDayPct' => 61.0, 'sevenDayResetsAt' => now()->addDays(3)->timestamp, 'observedAt' => now()->subMinutes(2)->timestamp,
        ])), [
            ['api-refactor', 'busy', 'office-app', 3],
            ['fix-login-redirect', 'waiting', 'office-app', 0, false, ['since' => 25]],
            ['write-release-notes', 'idle', 'docs'],
            ['tidy-css', 'busy', 'marketing-site'],
            ['migrate-db', 'done', 'billing', 0, false, ['since' => 40]],
            ['seo-audit', 'waiting', 'marketing-site', 0, true],
        ]);
        $this->agents($this->device($priya, 'Priya’s iMac', now()->addYear(), $this->usage(1_910_000, 88_000, 1_350_000, 140_000)), [
            ['payment-webhooks', 'blocked', 'globex-app'],
            ['pdf-export', 'busy', 'globex-app', 0, false, ['started' => 210]],
            ['<img src=x onerror=alert(1)>', 'stopped', 'scratch'],
            ['onboarding-copy', 'idle', 'globex-site'],
            ['invoice-pdf-fonts', 'done', 'globex-app', 0, false, ['since' => 95, 'started' => 160, 'gone' => true]],
        ]);
        $this->agents($this->device($tom, 'Tom’s Mac mini', now()->subHours(2), $this->usage(120_000, 9_400, 210_000, 18_000)), [
            ['nightly-reports', 'busy', 'analytics'],
            ['data-cleanup', 'waiting', 'analytics'],
        ]);
    }

    private function person(string $email, string $name, Company $company, ?array $avatar = null): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => $name,
            'password' => Hash::make(Str::random(32)),
            'company_id' => $company->id,
            'email_verified_at' => now(),
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(
                collect(range(1, 8))->map(fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
            'avatar' => $avatar,
        ])->save();
        $user->devices()->each(fn (Device $d) => $d->delete()); // agents cascade

        return $user;
    }

    private function device(User $user, string $name, $lastSeen, ?array $usage = null): Device
    {
        $device = new Device(['name' => $name]);
        $device->user_id = $user->id;
        $device->last_seen_at = $lastSeen;
        $device->usage = $usage;
        $device->usage_at = $usage ? now() : null;
        $device->save();

        return $device;
    }

    /** A device's Claude usage as the helper reports it: tokens today and an optional plan reading. */
    private function usage(int $input, int $output, int $cacheRead, int $cacheCreation, ?array $plan = null): array
    {
        return [
            'tokensToday' => ['input' => $input, 'output' => $output, 'cacheRead' => $cacheRead, 'cacheCreation' => $cacheCreation, 'date' => now()->toDateString()],
            'plan' => $plan,
        ];
    }

    /**
     * Rows: name, state, project, [subagents], [parked], [options: since = minutes in this state,
     * started = minutes since the session started, gone = it has already left].
     *
     * @param  list<array<int, mixed>>  $rows
     */
    private function agents(Device $device, array $rows): void
    {
        foreach ($rows as $desk => $row) {
            [$name, $state, $project] = $row;
            $opt = $row[5] ?? [];
            $started = now()->subMinutes($opt['started'] ?? 20 + 17 * $desk);
            $since = now()->subMinutes($opt['since'] ?? 3 + 2 * $desk);
            $session = (string) Str::uuid();
            Agent::forceCreate([
                'device_id' => $device->id,
                'user_id' => $device->user_id,
                'session_id' => $session,
                'short_id' => substr($session, 0, 8),
                'name' => $name,
                'kind' => $desk % 2 ? 'interactive' : 'background',
                'state' => $state,
                'project' => $project,
                'started_at' => $started,
                'subagents' => $row[3] ?? 0,
                'parked_state' => ($row[4] ?? false) ? $state : null,
                'state_changed_at' => $since,
                'done_at' => in_array($state, Agent::FINISHED, true) ? $since : null,
                'gone_at' => ($opt['gone'] ?? false) ? $since : null,
                'desk_slot' => $desk,
                'first_seen_at' => $started,
            ]);
        }
    }
}
