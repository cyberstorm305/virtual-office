<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TIMESTAMP columns stop at 2038-01-19 on MySQL/MariaDB, so a far-off startedAt (or clock) would 500
 * a report. DATETIME has no such limit. state_changed_at and done_at are already DATETIME.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dateTime('started_at')->nullable()->change();
            $table->dateTime('first_seen_at')->change();
            $table->dateTime('gone_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->change();
            $table->timestamp('first_seen_at')->change();
            $table->timestamp('gone_at')->nullable()->change();
        });
    }
};
