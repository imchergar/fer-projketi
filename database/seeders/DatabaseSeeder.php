<?php

namespace Database\Seeders;

use App\Enums\UserRole;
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

        // The admin/Swagger surfaces used to check one shared static
        // credential (admin/admin); they now check a real CRM user's own
        // email/password plus a role (see EnsureBasicAdminAuth,
        // App\Enums\UserRole). This is that account for local testing -
        // master outranks every other role, so it can also open the
        // Support/Operator-gated surfaces and create further operator
        // accounts via POST /api/users.
        User::factory()->create([
            'name' => 'Master Admin',
            'email' => 'master@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::Master,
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
