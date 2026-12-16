<?php

namespace App\Modules;

use App\Models\User;
use App\Modules\Contracts\ProfileEnricher;

/**
 * Core-owned registry of module profile enrichers.
 *
 * Modules register themselves here from their own service provider's
 * boot() method. The core only ever talks to this registry and the
 * ProfileEnricher contract - it never references a concrete module class.
 * This is what lets a module be added or removed by dropping (or deleting)
 * its modules/<Name>/module.php, with zero changes inside app/.
 */
class ProfileEnricherRegistry
{
    /** @var array<int, ProfileEnricher> */
    private array $enrichers = [];

    public function register(ProfileEnricher $enricher): void
    {
        $this->enrichers[] = $enricher;
    }

    /**
     * @return array<string, mixed> keyed by each enricher's key()
     */
    public function enrichAll(User $user): array
    {
        $data = [];

        foreach ($this->enrichers as $enricher) {
            $data[$enricher->key()] = $enricher->enrich($user);
        }

        return $data;
    }
}
