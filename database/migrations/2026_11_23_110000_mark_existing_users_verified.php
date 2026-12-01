<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Email verification arrived later. Everyone already here joined by invitation (the link went to their
 * inbox) or was created by an admin on the server, so they count as verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Nothing to undo: verified stays verified.
    }
};
