<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dateTime('state_changed_at')->nullable()->after('parked_state');
            $table->dateTime('done_at')->nullable()->after('state_changed_at');
            $table->index('done_at');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropIndex(['done_at']);
            $table->dropColumn(['state_changed_at', 'done_at']);
        });
    }
};
