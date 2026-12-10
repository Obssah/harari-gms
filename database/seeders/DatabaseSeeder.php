<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds synthetic data only, on every environment including staging (CLAUDE.md).
 * Module seeders are added with their modules in Phase 1B step 6.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DirectorySeeder::class);
    }
}
