<?php

namespace App\Modules;

use App\Models\User;
use App\Modules\Contracts\UserDeletionGuard;

/**
 * Core-owned registry of module user-deletion guards.
 *
 * Modules register themselves here from their own service provider's
 * boot() method, same as ProfileEnricherRegistry. The core only ever talks
 * to this registry and the UserDeletionGuard contract - it never
 * references a concrete module class.
 */
class UserDeletionGuardRegistry
{
    /** @var array<int, UserDeletionGuard> */
    private array $guards = [];

    public function register(UserDeletionGuard $guard): void
    {
        $this->guards[] = $guard;
    }

    /**
     * The first objection raised by any registered guard, or null if none
     * object - one veto is already enough to block the deletion, so this
     * stops at the first rather than collecting every module's reason.
     */
    public function firstObjection(User $user): ?string
    {
        foreach ($this->guards as $guard) {
            if ($reason = $guard->review($user)) {
                return $reason;
            }
        }

        return null;
    }
}
