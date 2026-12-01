<?php

use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates an admin', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Name', 'Admin')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();
    expect(User::where('email', 'admin@example.test')->first())->is_admin->toBeTrue()->name->toBe('Admin');
});

it('rejects short passwords', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'a@example.test')->expectsQuestion('Name', 'A')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'short')->expectsQuestion('Confirm password', 'short')->assertFailed();
});

it('rejects mismatched passwords', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'a@example.test')->expectsQuestion('Name', 'A')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery-2')
        ->assertFailed();
});

it('rejects an email already in use without promoting the user', function () {
    User::factory()->create(['email' => 'taken@example.test', 'is_admin' => false]);

    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'taken@example.test')->expectsQuestion('Name', 'A')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertFailed();

    expect(User::where('email', 'taken@example.test')->first()->is_admin)->toBeFalse();
});

it('rejects an invalid email', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'not-an-email')->expectsQuestion('Name', 'A')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertFailed();
});

it('rejects a missing or overlong name', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'a@example.test')->expectsQuestion('Name', '')->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertFailed();

    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'b@example.test')->expectsQuestion('Name', str_repeat('n', 61))->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('assigns the chosen team', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'pc@example.test')->expectsQuestion('Name', 'P')
        ->expectsQuestion('Team', 'globex')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(User::where('email', 'pc@example.test')->first()->company->slug)->toBe('globex');
});

it('fails on an unknown team', function () {
    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'x@example.test')->expectsQuestion('Name', 'X')
        ->expectsQuestion('Team', 'nope')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('uses the only office and team without asking', function () {
    Company::where('slug', 'globex')->delete();

    $this->artisan('office:make-admin')
        ->expectsQuestion('Email', 'solo@example.test')->expectsQuestion('Name', 'Solo')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(User::where('email', 'solo@example.test')->first())
        ->company->slug->toBe('initech')
        ->workspace_id->toBe(Workspace::where('slug', 'initech')->value('id'));
});

it('makes the first admin the owner of an office that has none, and leaves an existing owner alone', function () {
    $this->artisan('office:make-admin')->expectsQuestion('Email', 'first@example.test')->expectsQuestion('Name', 'First')
        ->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();
    $first = User::where('email', 'first@example.test')->first();
    expect(Workspace::where('slug', 'initech')->value('owner_id'))->toBe($first->id);

    $this->artisan('office:make-admin')->expectsQuestion('Email', 'second@example.test')->expectsQuestion('Name', 'Second')
        ->expectsQuestion('Team', 'initech')
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();
    expect(Workspace::where('slug', 'initech')->value('owner_id'))->toBe($first->id);
});

it('asks which office when there are several', function () {
    Workspace::forceCreate(['name' => 'Other', 'slug' => 'other']);

    $this->artisan('office:make-admin')->expectsQuestion('Office (workspace slug)', 'nope')->assertFailed();
});
