<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/** The plain recovery codes Fortify stores for $user. */
function recoveryCodes(User $user): array
{
    return $user->fresh()->recoveryCodes();
}

it('offers change-password and recovery-code sections on My profile', function () {
    $this->actingAs(member())->get('/settings/profile')->assertOk()
        ->assertSee('Change password')
        ->assertSee('action="'.route('user-password.update').'"', false)
        ->assertSee('name="current_password"', false)
        ->assertSee('Recovery codes')
        ->assertSee('action="'.route('settings.recovery-codes').'"', false)
        ->assertSee('action="'.route('settings.recovery-codes.regenerate').'"', false);
});

it('changes the password only with the current one', function () {
    $me = member();

    $this->actingAs($me)->from('/settings/profile')->put('/user/password', [
        'current_password' => 'wrong-password',
        'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
    ])->assertRedirect('/settings/profile')->assertSessionHasErrorsIn('updatePassword', 'current_password');
    expect(Hash::check('password', $me->fresh()->password))->toBeTrue();

    $this->actingAs($me)->from('/settings/profile')->put('/user/password', [
        'current_password' => 'password',
        'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
    ])->assertRedirect('/settings/profile')->assertSessionHasNoErrors();
    expect(Hash::check('a-brand-new-password', $me->fresh()->password))->toBeTrue();

    $this->actingAs($me)->get('/settings/profile')->assertSee('Password changed.');
});

it('asks for at least 12 characters, like invites do', function () {
    $me = member();
    $this->actingAs($me)->from('/settings/profile')->put('/user/password', [
        'current_password' => 'password', 'password' => 'short-pass1', 'password_confirmation' => 'short-pass1',
    ])->assertSessionHasErrorsIn('updatePassword', 'password');
    expect(Hash::check('password', $me->fresh()->password))->toBeTrue();
});

it('shows recovery codes only after the password is confirmed', function () {
    $me = member();
    $codes = recoveryCodes($me);

    $this->actingAs($me)->from('/settings/profile')->post('/settings/recovery-codes', ['password' => 'nope'])
        ->assertRedirect('/settings/profile')->assertSessionHasErrorsIn('recoveryCodes', 'password');

    $this->actingAs($me)->post('/settings/recovery-codes', ['password' => 'password'])
        ->assertOk()->assertSee($codes[0])->assertSee($codes[7]);
});

it('regenerates recovery codes after the password is confirmed', function () {
    $me = member();
    $old = recoveryCodes($me);

    $this->actingAs($me)->from('/settings/profile')->post('/settings/recovery-codes/regenerate', ['password' => 'nope'])
        ->assertSessionHasErrorsIn('recoveryCodes', 'password');
    expect(recoveryCodes($me))->toBe($old);

    $response = $this->actingAs($me)->post('/settings/recovery-codes/regenerate', ['password' => 'password'])->assertOk();
    $new = recoveryCodes($me);
    expect($new)->not->toBe($old)->toHaveCount(8);
    $response->assertSee($new[0])->assertDontSee($old[0])->assertSee('New recovery codes');
});

it('signs out other sessions and remember-me logins on a password change, but keeps this one', function () {
    $me = member();
    $me->forceFill(['remember_token' => 'old-remember-token'])->save();
    $current = str_repeat('c', 40);
    foreach (['other-browser' => $me->id, $current => $me->id] as $id => $uid) {
        \Illuminate\Support\Facades\DB::table('sessions')->insert(['id' => $id, 'user_id' => $uid, 'payload' => '', 'last_activity' => time()]);
    }

    $this->actingAs($me)->withCookie(config('session.cookie'), $current)->from('/settings/profile')->put('/user/password', [
        'current_password' => 'password',
        'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
    ])->assertRedirect('/settings/profile')->assertSessionHasNoErrors();

    $ids = \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $me->id)->pluck('id')->all();
    expect($ids)->toBe([$current])
        ->and($me->fresh()->remember_token)->not->toBe('old-remember-token')->not->toBeEmpty()
        ->and(auth()->guard('web')->getProvider()->retrieveByToken($me->id, 'old-remember-token'))->toBeNull();
    $this->assertAuthenticatedAs($me);
});
