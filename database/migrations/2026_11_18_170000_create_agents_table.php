<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            // Both cascade: removing a device (revoke) or a person removes their agents.
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('session_id', 100);
            $table->string('short_id', 32)->nullable();
            $table->string('name', 200);
            $table->string('kind', 20);
            $table->string('state', 20);
            $table->string('project', 120)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->unsignedTinyInteger('subagents')->default(0);
            $table->unsignedInteger('desk_slot');
            $table->timestamp('first_seen_at');
            $table->timestamp('gone_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'session_id']);
            $table->index(['user_id', 'gone_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agents');
    }
};
