<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Deliberately seeds nothing: a stray `db:seed` on a live server must never create a login.
     * Companies come from their migration, people from invites (the first admin from
     * `office:make-admin`). For a local demo office use DemoOfficeSeeder (local environment only).
     */
    public function run(): void
    {
        //
    }
}
