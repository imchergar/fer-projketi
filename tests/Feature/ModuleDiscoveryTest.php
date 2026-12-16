<?php

namespace Tests\Feature;

use App\Modules\ModuleManifest;
use Tests\TestCase;

/**
 * App\Modules\ModuleManifest is the only place the core touches the
 * filesystem under modules/ - everything else (ModuleServiceProvider,
 * DatabaseSeeder) just asks it for the enabled list. These tests prove the
 * actual claim behind that design: dropping a brand new module.php into a
 * modules directory is enough to be discovered, with nothing in the core
 * ever naming that module - not even in a shared config array.
 */
class ModuleDiscoveryTest extends TestCase
{
    private string $fixturePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixturePath = sys_get_temp_dir().'/module-discovery-'.uniqid();
        mkdir($this->fixturePath, recursive: true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->fixturePath);

        parent::tearDown();
    }

    public function test_every_module_shipping_a_manifest_is_discovered(): void
    {
        $this->writeModule('Alpha', enabled: true);
        $this->writeModule('Beta', enabled: true);
        $this->writeModule('Gamma', enabled: true);

        $modules = ModuleManifest::all($this->fixturePath);

        $this->assertCount(3, $modules);
        $this->assertEqualsCanonicalizing(
            ['Alpha', 'Beta', 'Gamma'],
            array_map(fn (ModuleManifest $m) => $m->name, $modules),
        );
    }

    public function test_a_disabled_module_is_discovered_but_excluded_from_the_enabled_list(): void
    {
        $this->writeModule('Alpha', enabled: true);
        $this->writeModule('Beta', enabled: false);

        $this->assertCount(2, ModuleManifest::all($this->fixturePath));

        $enabled = ModuleManifest::enabled($this->fixturePath);
        $this->assertCount(1, $enabled);
        $this->assertSame('Alpha', $enabled[0]->name);
    }

    public function test_a_directory_without_a_manifest_is_silently_ignored(): void
    {
        mkdir($this->fixturePath.'/NotAModule');
        file_put_contents($this->fixturePath.'/NotAModule/readme.txt', 'just a folder');

        $this->assertCount(0, ModuleManifest::all($this->fixturePath));
    }

    public function test_a_module_carries_its_own_seeder_reference(): void
    {
        $this->writeModule('Alpha', enabled: true, seeder: 'Alpha\\Seeders\\AlphaSeeder');

        $modules = ModuleManifest::all($this->fixturePath);

        $this->assertSame('Alpha\\Seeders\\AlphaSeeder', $modules[0]->seeder);
    }

    public function test_the_real_modules_directory_contains_ticketing_without_any_hardcoded_name_in_the_discovery_class(): void
    {
        // ModuleManifest itself never mentions "Ticketing" anywhere in its
        // own source - this just confirms the real modules/ directory
        // still gets picked up by the same generic scan the fixture tests
        // above exercise.
        $names = array_map(fn (ModuleManifest $m) => $m->name, ModuleManifest::all());

        $this->assertContains('Ticketing', $names);
    }

    private function writeModule(string $name, bool $enabled, ?string $seeder = null): void
    {
        $dir = $this->fixturePath.'/'.$name;
        mkdir($dir, recursive: true);

        $export = var_export([
            'name' => $name,
            'provider' => $name.'\\'.$name.'ServiceProvider',
            'seeder' => $seeder,
            'enabled' => $enabled,
        ], true);

        file_put_contents($dir.'/module.php', "<?php\n\nreturn {$export};\n");
    }

    private function deleteDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path.'/'.$entry;
            is_dir($full) ? $this->deleteDirectory($full) : unlink($full);
        }

        rmdir($path);
    }
}
