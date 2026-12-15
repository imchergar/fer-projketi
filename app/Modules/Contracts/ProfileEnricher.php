<?php

namespace App\Modules\Contracts;

use App\Models\User;

/**
 * Service Provider Interface (SPI) through which optional modules attach
 * extra data to a user's profile without the core ever knowing which
 * modules exist. The core only depends on this interface + the registry
 * below; a module depends on the core by implementing it.
 */
interface ProfileEnricher
{
    /**
     * Key under which this module's data appears in the profile response,
     * e.g. "ticketing".
     */
    public function key(): string;

    /**
     * Build this module's contribution to the given user's profile.
     * Must not throw for a user who has no data in the module — return
     * an empty/neutral structure instead.
     *
     * @return array<string, mixed>
     */
    public function enrich(User $user): array;
}
