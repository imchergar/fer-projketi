<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\ModuleManifest;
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
        // module: each enabled module's own module.php says which seeder
        // to run, discovered the same way its service provider is.
        foreach (ModuleManifest::enabled() as $module) {
            if ($module->seeder !== null) {
                $this->call($module->seeder);
            }
        }
    }
}
