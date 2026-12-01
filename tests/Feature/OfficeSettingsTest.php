<?php

use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\TokenHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A second office with its owner signed in. */
function ownOffice(): array
{
    $ws = Workspace::forceCreate(['name' => 'Studio North', 'slug' => 'studio-north']);
    $team = Company::forceCreate(['workspace_id' => $ws->id, 'name' => 'Studio North', 'slug' => 'studio-north', 'accent' => '#75e6e2']);
    $owner = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id, 'name' => 'Olive Owner']);
    $owner->forceFill(['is_admin' => true])->save();
    $ws->forceFill(['owner_id' => $owner->id])->save();
    app(CurrentWorkspace::class)->set($ws);

    return [$ws, $team, $owner];
}

it('lets an admin rename the office and set its timezone and shared plan', function () {
    [$ws, , $owner] = ownOffice();

    $this->actingAs($owner)->put('/admin/office', ['name' => 'Studio South', 'timezone' => 'America/New_York', 'shared_plan' => '1'])
        ->assertRedirect()->assertSessionHas('status');

    expect($ws->fresh())->name->toBe('Studio South')->timezone->toBe('America/New_York')->shared_plan->toBeTrue();
    $this->actingAs($owner)->put('/admin/office', ['name' => 'X', 'timezone' => 'Mars/Olympus'])->assertSessionHasErrors('timezone');
});

it('keeps office settings to admins', function () {
    [$ws, $team] = ownOffice();
    $member = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);

    $this->actingAs($member)->get('/admin/office')->assertForbidden();
    $this->actingAs($member)->put('/admin/office', ['name' => 'Mine', 'timezone' => 'UTC'])->assertForbidden();
});

it('adds, renames and removes teams, but never the last one or one with people in it', function () {
    [$ws, $team, $owner] = ownOffice();

    $this->actingAs($owner)->post('/admin/teams', ['name' => 'Partners', 'accent' => '#f0b35a'])->assertRedirect();
    $partners = Company::where('name', 'Partners')->firstOrFail();
    expect($partners->workspace_id)->toBe($ws->id)->and($partners->slug)->toBe('partners');

    $this->actingAs($owner)->patch("/admin/teams/{$partners->id}", ['name' => 'Friends', 'accent' => '#8fd17a'])->assertRedirect();
    expect($partners->fresh())->name->toBe('Friends')->accent->toBe('#8fd17a');
    $this->actingAs($owner)->post('/admin/teams', ['name' => 'Evil', 'accent' => 'red;}'])->assertSessionHasErrors('accent');

    $this->actingAs($owner)->delete("/admin/teams/{$team->id}")->assertStatus(422);       // the owner is in it
    $this->actingAs($owner)->delete("/admin/teams/{$partners->id}")->assertRedirect();     // empty: fine
    $owner->forceFill(['company_id' => $team->id])->save();
    expect(Company::count())->toBe(1);
});

it('moves people between teams and makes and unmakes admins, never the owner or yourself', function () {
    [$ws, $team, $owner] = ownOffice();
    $other = Company::create(['name' => 'Other', 'slug' => 'other', 'accent' => '#6590a3']);
    $sam = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);

    $this->actingAs($owner)->patch("/admin/people/{$sam->id}/team", ['company_id' => $other->id])->assertRedirect();
    $this->actingAs($owner)->patch("/admin/people/{$sam->id}/admin", ['admin' => 1])->assertRedirect();
    expect($sam->fresh())->company_id->toBe($other->id)->is_admin->toBeTrue();

    $this->actingAs($sam->fresh())->patch("/admin/people/{$owner->id}/admin", ['admin' => 0])->assertStatus(422);
    $this->actingAs($owner)->patch("/admin/people/{$owner->id}/admin", ['admin' => 0])->assertStatus(422);
});

it('lets only the owner take admin rights away from another admin', function () {
    [$ws, $team, $owner] = ownOffice();
    $a = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);
    $a->forceFill(['is_admin' => true])->save();
    $b = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);
    $b->forceFill(['is_admin' => true])->save();
    $member = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);

    // A plain admin cannot demote another admin (that would open them up to a reset link)...
    $this->actingAs($a)->patch("/admin/people/{$b->id}/admin", ['admin' => 0])->assertForbidden();
    expect($b->fresh()->is_admin)->toBeTrue();
    expect($this->actingAs($a)->get('/admin/office')->getContent())
        ->not->toContain('action="'.route('admin.people.admin', $b).'"')
        ->toContain('action="'.route('admin.people.admin', $member).'"');

    // ...but can still make and unmake a member an admin, as before.
    $this->actingAs($a)->patch("/admin/people/{$member->id}/admin", ['admin' => 1])->assertRedirect();
    expect($member->fresh()->is_admin)->toBeTrue();

    // The owner can demote any admin.
    $this->actingAs($owner)->patch("/admin/people/{$b->id}/admin", ['admin' => 0])->assertRedirect();
    expect($b->fresh()->is_admin)->toBeFalse();
});

it('lets only the owner hand over ownership, to someone in the office', function () {
    [$ws, $team, $owner] = ownOffice();
    $sam = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);
    $sam->forceFill(['is_admin' => true])->save();

    $this->actingAs($sam)->post('/admin/office/transfer', ['user_id' => $sam->id])->assertForbidden();
    $this->actingAs($owner)->post('/admin/office/transfer', ['user_id' => $sam->id])->assertRedirect();

    expect($ws->fresh()->owner_id)->toBe($sam->id);
});
