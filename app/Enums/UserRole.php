<?php

namespace App\Enums;

/**
 * A CRM user's privilege level. Plain customers (the default, "user") have
 * none of the ranks below - they can use their own account through the API
 * but can't open any operator-facing surface at all.
 *
 * Ranked low to high; "atLeast()" is the only thing anything in the app
 * should ever check (never compare `=== UserRole::Master` directly), so
 * that a Master automatically gets everything a Support or Operator can
 * do, without every call site having to list every role that qualifies.
 */
enum UserRole: string
{
    case User = 'user';
    case Support = 'support';
    case Operator = 'operator';
    case Master = 'master';

    /**
     * Higher = more privileged. Index in this list, not an arbitrary
     * number, so the ordering is always obvious from reading it.
     */
    private const ORDER = [self::User, self::Support, self::Operator, self::Master];

    public function level(): int
    {
        return array_search($this, self::ORDER, strict: true);
    }

    public function atLeast(self $minimum): bool
    {
        return $this->level() >= $minimum->level();
    }
}
