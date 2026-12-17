<?php

namespace App\Modules\Contracts;

use App\Models\User;

/**
 * Service Provider Interface (SPI) through which an optional module can
 * object to a CRM user being deleted, without the core ever knowing which
 * modules exist - the same shape as ProfileEnricher, just "does anyone
 * object?" instead of "does anyone have data to add?". The core only
 * depends on this interface + UserDeletionGuardRegistry; a module depends
 * on the core by implementing it.
 */
interface UserDeletionGuard
{
    /**
     * Review whether $user may be deleted from this module's perspective.
     *
     * Return null to raise no objection. Return a human-readable
     * (Croatian) reason to veto the deletion - it's surfaced to the caller
     * as-is, so it must already read like something an operator should see.
     */
    public function review(User $user): ?string;
}
