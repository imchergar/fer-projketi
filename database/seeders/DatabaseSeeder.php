<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::factory()->create([
            'name' => 'Demo User',
            'email' => 'demo@example.com',
            'password' => bcrypt('password'),
        ]);

        User::factory(9)->create();

        // Module demo data is seeded without this class ever naming a
        // module: config/modules.php lists which seeders to run, the same
        // way it lists which service providers to boot.
        foreach (config('modules.seeders', []) as $seeder) {
            $this->call($seeder);
        }
    }
}
