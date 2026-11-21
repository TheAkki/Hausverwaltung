<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Main database seeder: orders the reference-data seeders, creates the
 * Administrator account (AdminUserSeeder – aborts if it already exists) and
 * delegates to TestDataSeeder for optional fixture data. No account with a known
 * password is created.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(CostCategorySeeder::class);
        $this->call(BillingTemplateSeeder::class);
        $this->call(ThemeSeeder::class);
        $this->call(AdminUserSeeder::class);

        $this->call(TestDataSeeder::class);
    }
}
