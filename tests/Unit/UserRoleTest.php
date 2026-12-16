<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use Tests\TestCase;

class UserRoleTest extends TestCase
{
    public function test_roles_are_ranked_from_user_to_master(): void
    {
        $this->assertTrue(UserRole::Master->level() > UserRole::Operator->level());
        $this->assertTrue(UserRole::Operator->level() > UserRole::Support->level());
        $this->assertTrue(UserRole::Support->level() > UserRole::User->level());
    }

    public function test_a_role_is_at_least_itself(): void
    {
        foreach (UserRole::cases() as $role) {
            $this->assertTrue($role->atLeast($role));
        }
    }

    public function test_a_higher_role_satisfies_a_lower_minimum(): void
    {
        $this->assertTrue(UserRole::Master->atLeast(UserRole::User));
        $this->assertTrue(UserRole::Master->atLeast(UserRole::Support));
        $this->assertTrue(UserRole::Master->atLeast(UserRole::Operator));
        $this->assertTrue(UserRole::Operator->atLeast(UserRole::Support));
    }

    public function test_a_lower_role_never_satisfies_a_higher_minimum(): void
    {
        $this->assertFalse(UserRole::User->atLeast(UserRole::Support));
        $this->assertFalse(UserRole::Support->atLeast(UserRole::Operator));
        $this->assertFalse(UserRole::Operator->atLeast(UserRole::Master));
    }
}
