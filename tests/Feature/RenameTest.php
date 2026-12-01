<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function renameAdmin(): User
{
    $user = User::factory()->withTwoFactor()->create();
    $user->is_admin = true;
    $user->save();

    return $user;
}

it('shows my profile with a read-only email and the nav link', function () {
    $me = member();

    $this->actingAs($me)->get('/settings/profile')->assertOk()
        ->assertSee('value="'.e($me->name).'"', false)->assertSee($me->email)
        ->assertSee('My profile')->assertSee(route('settings.profile'), false)
        ->assertDontSee('name="email"', false);
});

it('renames me, trims and collapses whitespace, and flashes Saved', function () {
    $me = member();

    $this->actingAs($me)->put('/settings/profile', ['name' => "  Matt \u{00A0}  R.  "])
        ->assertRedirect('/settings/profile')->assertSessionHas('status', 'Saved.');

    expect($me->fresh()->name)->toBe('Matt R.');
    $this->get('/settings/profile')->assertSee('Saved.');
});

it('rejects empty, too long and control-character names for myself', function (mixed $bad) {
    $me = member();
    $old = $me->name;

    $this->actingAs($me)->from('/settings/profile')->put('/settings/profile', ['name' => $bad])
        ->assertRedirect('/settings/profile')->assertSessionHasErrors('name', null, 'rename');

    expect($me->fresh()->name)->toBe($old);
})->with([
    'empty' => '',
    'whitespace only' => '   ',
    'missing' => null,
    '61 chars' => str_repeat('a', 61),
    'newline' => "Mat\nt",
    'tab' => "Mat\tt",
    'nul' => "Mat\0t",
    'zero width' => "Mat\u{200B}t",
]);

it('accepts exactly 60 characters', function () {
    $me = member();
    $this->actingAs($me)->put('/settings/profile', ['name' => str_repeat('é', 60)])->assertSessionHasNoErrors();
    expect(mb_strlen($me->fresh()->name))->toBe(60);
});

it('only ever renames the signed-in user, ignoring a smuggled id', function () {
    $me = member();
    $other = member();
    $otherName = $other->name;

    $this->actingAs($me)->put('/settings/profile', ['name' => 'Mine', 'id' => $other->id, 'user_id' => $other->id]);

    expect($me->fresh()->name)->toBe('Mine')->and($other->fresh()->name)->toBe($otherName);
});

it('requires sign-in for the profile page', function () {
    $this->get('/settings/profile')->assertRedirect();
    $this->put('/settings/profile', ['name' => 'X'])->assertRedirect();
});

it('lets an admin rename anyone, including themself', function () {
    $admin = renameAdmin();
    $other = member();

    $this->actingAs($admin)->patch("/admin/people/{$other->id}/name", ['name' => ' Matt  B '])
        ->assertRedirect('/admin/people')->assertSessionHas('status');
    expect($other->fresh()->name)->toBe('Matt B');

    $this->patch("/admin/people/{$admin->id}/name", ['name' => 'Boss'])->assertRedirect('/admin/people');
    expect($admin->fresh()->name)->toBe('Boss');

    $this->get('/admin/people')->assertOk()->assertSee('Rename')->assertSee('Matt B');
});

it('rejects invalid admin renames', function () {
    $admin = renameAdmin();
    $other = member();
    $old = $other->name;

    foreach (['', str_repeat('a', 61), "a\x07b"] as $bad) {
        $this->actingAs($admin)->from('/admin/people')->patch("/admin/people/{$other->id}/name", ['name' => $bad])
            ->assertSessionHasErrors('name', null, 'rename');
    }

    expect($other->fresh()->name)->toBe($old);
});

it('returns 403 when a non-admin renames someone, themself included', function () {
    $member = member();
    $other = member();
    $old = $other->name;

    $this->actingAs($member)->patch("/admin/people/{$other->id}/name", ['name' => 'Hacked'])->assertForbidden();
    $this->patch("/admin/people/{$member->id}/name", ['name' => 'Hacked'])->assertForbidden();

    expect($other->fresh()->name)->toBe($old);
});

it('escapes a hostile name on the admin page', function () {
    $admin = renameAdmin();
    $other = member();
    $this->actingAs($admin)->patch("/admin/people/{$other->id}/name", ['name' => '<img src=x onerror=alert(1)>']);

    $this->get('/admin/people')->assertDontSee('<img src=x onerror', false)->assertSee('&lt;img src=x', false);
});

it('shows the new name in the feed immediately', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('a')]);
    $this->actingAs($me)->put('/settings/profile', ['name' => 'Matt Two']);

    app('auth')->forgetGuards();
    $f = $this->actingAs($me)->getJson('/api/v1/office')->assertOk()->json();
    expect($f['people'][0]['name'])->toBe('Matt Two');

    $admin = renameAdmin();
    $this->actingAs($admin)->patch("/admin/people/{$me->id}/name", ['name' => 'Matt Three']);
    app('auth')->forgetGuards();
    expect($this->actingAs($me)->getJson('/api/v1/office')->json('people.0.name'))->toBe('Matt Three');
});
