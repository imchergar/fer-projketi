<?php

namespace App\Modules;

/**
 * One module's self-description, read from its own modules/<Name>/module.php.
 *
 * This is the only class in the core that ever touches the filesystem under
 * modules/ - and it does so generically, by scanning directories rather
 * than importing anything. A module announces itself by shipping a
 * module.php; the core discovers it, it is never told it exists. This is
 * what makes adding a 2nd, 3rd, or Nth module (modules/Booking,
 * modules/Termini, ...) a matter of dropping a folder in - zero edits to
 * this file, ModuleServiceProvider, DatabaseSeeder, or anywhere else under
 * app/.
 *
 * module.php is deliberately plain PHP returning an array (like any
 * Laravel config file) rather than a static JSON manifest, so a module can
 * call env() in its own 'enabled' key exactly the way config/*.php always
 * could - e.g. 'enabled' => env('TICKETING_MODULE_ENABLED', true). Being
 * outside config/, it's also never swept up by `php artisan config:cache`,
 * so a module's enabled flag always reflects the current environment.
 */
final class ModuleManifest
{
    public function __construct(
        public readonly string $name,
        public readonly string $provider,
        public readonly ?string $seeder,
        public readonly bool $enabled,
    ) {}

    /**
     * Every discovered module, enabled or not.
     *
     * @return array<int, self>
     */
    public static function all(?string $modulesPath = null): array
    {
        $modulesPath ??= base_path('modules');

        if (! is_dir($modulesPath)) {
            return [];
        }

        $modules = [];

        foreach (scandir($modulesPath) as $entry) {
            $manifestPath = $modulesPath.'/'.$entry.'/module.php';

            if (! is_file($manifestPath)) {
                continue;
            }

            $manifest = require $manifestPath;

            if (! is_array($manifest) || empty($manifest['name']) || empty($manifest['provider'])) {
                continue;
            }

            $modules[] = new self(
                name: $manifest['name'],
                provider: $manifest['provider'],
                seeder: $manifest['seeder'] ?? null,
                enabled: (bool) ($manifest['enabled'] ?? true),
            );
        }

        return $modules;
    }

    /**
     * @return array<int, self>
     */
    public static function enabled(?string $modulesPath = null): array
    {
        return array_values(array_filter(
            self::all($modulesPath),
            fn (self $module) => $module->enabled,
        ));
    }
}
