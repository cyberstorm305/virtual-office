<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'invitations'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            });
        }

        $first = DB::table('companies')->orderBy('id')->value('id');

        foreach (['users', 'invitations'] as $name) {
            DB::table($name)->whereNull('company_id')->update(['company_id' => $first]);

            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('company_id')->nullable(false)->change();
            });
        }
    }

    public function down(): void
    {
        foreach (['users', 'invitations'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('company_id');
            });
        }
    }
};
