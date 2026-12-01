<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            // Removing a person removes their history. There is deliberately no device FK: revoking or
            // deleting a Mac keeps its history (the machine is just a string).
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('machine', 110);
            $table->date('date');
            $table->unsignedBigInteger('input')->default(0);
            $table->unsignedBigInteger('output')->default(0);
            $table->unsignedBigInteger('cache_read')->default(0);
            $table->unsignedBigInteger('cache_creation')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'machine', 'date']);
            $table->index(['workspace_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('token_days');
    }
};
