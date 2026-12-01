<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Workspaces: the office everything belongs to. A fresh install gets one, named from OFFICE_NAME with
 * the timezone and shared-plan settings from the environment; every existing row is moved into it.
 */
return new class extends Migration
{
    /** Tables whose rows belong to exactly one workspace. */
    private const TENANT_TABLES = ['companies', 'users', 'invitations', 'pairing_codes', 'devices', 'agents', 'office_settings'];

    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->string('timezone', 64)->default('Europe/London');
            $table->boolean('shared_plan')->default(false);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        $name = (string) config('office.name', 'Our office');
        $office = DB::table('workspaces')->insertGetId([
            'name' => $name,
            'slug' => Str::slug($name) ?: 'office',
            'timezone' => (string) config('office.timezone', 'Europe/London'),
            'shared_plan' => (bool) config('office.shared_plan', false),
            'owner_id' => DB::table('users')->where('is_admin', true)->orderBy('id')->value('id'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (self::TENANT_TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('workspace_id')->nullable()->after('id')->constrained('workspaces')->cascadeOnDelete();
            });
            DB::table($name)->update(['workspace_id' => $office]);
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('workspace_id')->nullable(false)->change();
            });
        }

        // Keys that were unique across the whole hub are now unique per workspace.
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->unique(['workspace_id', 'slug']);
        });
        Schema::table('office_settings', function (Blueprint $table) {
            $table->dropUnique(['key']);
            $table->unique(['workspace_id', 'key']);
        });
    }

    public function down(): void
    {
        // Foreign keys first: MySQL won't drop a unique index a foreign key still relies on.
        foreach (array_reverse(self::TENANT_TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['workspace_id']);
            });
        }
        Schema::table('office_settings', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'key']);
            $table->unique('key');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'slug']);
            $table->unique('slug');
        });
        foreach (array_reverse(self::TENANT_TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('workspace_id');
            });
        }
        Schema::dropIfExists('workspaces');
    }
};
