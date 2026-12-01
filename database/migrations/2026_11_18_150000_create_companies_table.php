<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('accent', 7);
            $table->timestamps();
        });

        $now = now();
        // A fresh install starts with one team named after the office; admins add more in Office settings.
        $name = (string) config('office.name', 'Our office');
        DB::table('companies')->insert([
            'name' => $name, 'slug' => Str::slug($name) ?: 'team', 'accent' => '#75e6e2', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
