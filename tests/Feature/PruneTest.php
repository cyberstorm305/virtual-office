<?php

use App\Models\Agent;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\PairingCode;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('deletes agents gone over 24h but keeps recent ones', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('old'), s('new'), s('live')]);
    Agent::where('session_id', 'old')->update(['gone_at' => now()->subHours(25)]);
    Agent::where('session_id', 'new')->update(['gone_at' => now()->subHours(23)]);

    $this->artisan('office:prune')->assertSuccessful();
    expect(Agent::orderBy('session_id')->pluck('session_id')->all())->toBe(['live', 'new']);
});

it('deletes agents of devices silent over 7 days and keeps 6 days', function () {
    [$stale, $ts] = pairedDevice();
    [$ok, $to] = pairedDevice();
    sendReport($ts, [s('stale')]);
    sendReport($to, [s('ok')]);
    $stale->forceFill(['last_seen_at' => now()->subDays(8)])->save();
    $ok->forceFill(['last_seen_at' => now()->subDays(6)])->save();

    $this->artisan('office:prune')->assertSuccessful();
    expect(Agent::pluck('session_id')->all())->toBe(['ok']);
});

it('deletes old used or expired pairing codes and stale invitations', function () {
    $user = member();
    $mk = fn ($h, $used, $exp) => PairingCode::create([
        'user_id' => $user->id, 'code_hash' => $h, 'used_at' => $used, 'expires_at' => $exp,
    ]);
    $mk('expired-old', null, now()->subDays(2));
    $mk('used-old', now()->subDays(2), now()->subDays(2));
    $mk('expired-recent', null, now()->subHour());
    $mk('valid', null, now()->addMinutes(10));

    $company = Company::first();
    $inv = fn ($e, $exp, $acc = null) => Invitation::create([
        'email' => "$e@example.test", 'token_hash' => $e, 'invited_by' => $user->id,
        'company_id' => $company->id, 'expires_at' => $exp,
    ])->forceFill(['accepted_at' => $acc])->save();
    $inv('old', now()->subDays(2));
    $inv('recent', now()->subHour());
    $inv('accepted', now()->subDays(2), now()->subDays(5));
    $inv('valid', now()->addDays(3));

    $this->artisan('office:prune')->assertSuccessful();
    expect(PairingCode::orderBy('code_hash')->pluck('code_hash')->all())->toBe(['expired-recent', 'valid'])
        ->and(Invitation::orderBy('token_hash')->pluck('token_hash')->all())->toBe(['accepted', 'recent', 'valid']);
});

it('is scheduled hourly', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains($e->command, 'office:prune'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 * * * *');
});
