<?php

namespace Tests;

use App\Models\Company;
use App\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Single-office tests run in the install's own office (created by the workspaces migration, named
        // Initech by OFFICE_NAME in phpunit.xml) unless someone
        // is signed in. Isolation tests call withoutWorkspaceFallback() to see the fail-closed behaviour.
        $this->app->make(CurrentWorkspace::class)->setFallback(
            fn (): ?int => Workspace::where('slug', 'initech')->value('id'),
        );

        // A second team in that office (fresh installs start with one), for tests that need two.
        if ($this->app->bound('db') && Schema::hasTable('companies') && ($ws = Workspace::where('slug', 'initech')->value('id'))) {
            Company::withoutGlobalScopes()->firstOrCreate(['workspace_id' => $ws, 'slug' => 'globex'], ['name' => 'Globex', 'accent' => '#6590a3']);
        }
    }

    protected function withoutWorkspaceFallback(): static
    {
        $this->app->make(CurrentWorkspace::class)->setFallback(null);

        return $this;
    }
}
