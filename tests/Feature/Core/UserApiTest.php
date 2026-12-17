<?php

namespace Tests\Feature\Core;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserApiTest extends TestCase
{
    use RefreshDatabase;

    private function authenticated(): User
    {
        $actor = User::factory()->create();
        $this->actingAs($actor, 'sanctum');

        return $actor;
    }

    private function authenticatedAsMaster(): User
    {
        $actor = User::factory()->master()->create();
        $this->actingAs($actor, 'sanctum');

        return $actor;
    }

    private function authenticatedAsSupport(): User
    {
        $actor = User::factory()->support()->create();
        $this->actingAs($actor, 'sanctum');

        return $actor;
    }

    public function test_it_creates_a_user(): void
    {
        $this->authenticatedAsMaster();

        $response = $this->postJson('/api/users', [
            'name' => 'Ana Anić',
            'email' => 'ana@example.com',
            'password' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'ana@example.com')
            ->assertJsonPath('data.role', 'user');
        $this->assertDatabaseHas('users', ['email' => 'ana@example.com']);
    }

    public function test_creating_a_user_requires_the_master_role(): void
    {
        $this->authenticated(); // plain "user" role

        $this->postJson('/api/users', [
            'name' => 'Ana Anić',
            'email' => 'ana@example.com',
            'password' => 'password123',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'ana@example.com']);
    }

    public function test_a_master_can_set_a_role_on_the_new_user(): void
    {
        $this->authenticatedAsMaster();

        $this->postJson('/api/users', [
            'name' => 'Nova Operaterka',
            'email' => 'operater@example.com',
            'password' => 'password123',
            'role' => 'operator',
        ])->assertCreated()->assertJsonPath('data.role', 'operator');
    }

    public function test_it_rejects_duplicate_email(): void
    {
        $this->authenticatedAsMaster();
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/users', [
            'name' => 'Netko',
            'email' => 'taken@example.com',
            'password' => 'password123',
        ])->assertUnprocessable();
    }

    public function test_only_a_master_can_change_an_existing_users_role(): void
    {
        $this->authenticated(); // plain "user" role
        $target = User::factory()->create();

        $this->putJson("/api/users/{$target->id}", ['role' => 'master'])
            ->assertForbidden();

        $this->assertSame(UserRole::User, $target->fresh()->role);
    }

    public function test_a_master_can_change_an_existing_users_role(): void
    {
        $this->authenticatedAsMaster();
        $target = User::factory()->create();

        $this->putJson("/api/users/{$target->id}", ['role' => 'support'])
            ->assertOk()
            ->assertJsonPath('data.role', 'support');
    }

    public function test_self_registration_can_never_set_a_role(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Pokušaj Prevare',
            'email' => 'attacker@example.com',
            'password' => 'password123',
            'role' => 'master',
        ]);

        $response->assertCreated();
        $this->assertSame(UserRole::User, User::where('email', 'attacker@example.com')->first()->role);
    }

    public function test_it_updates_a_user(): void
    {
        $this->authenticated();
        $user = User::factory()->create();

        $this->putJson("/api/users/{$user->id}", ['name' => 'Novo Ime'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Novo Ime');
    }

    public function test_it_searches_users_by_name_or_email(): void
    {
        $this->authenticatedAsSupport();
        User::factory()->create(['name' => 'Ivan Horvat', 'email' => 'ivan@example.com']);
        User::factory()->create(['name' => 'Marko Marić', 'email' => 'marko@example.com']);

        $response = $this->getJson('/api/users?search=ivan');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('name');
        $this->assertTrue($names->contains('Ivan Horvat'));
        $this->assertFalse($names->contains('Marko Marić'));
    }

    public function test_it_deletes_a_user(): void
    {
        $this->authenticatedAsMaster();
        $user = User::factory()->create();

        $this->deleteJson("/api/users/{$user->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_deleting_a_user_requires_the_master_role(): void
    {
        $this->authenticated(); // plain "user" role
        $target = User::factory()->create();

        $this->deleteJson("/api/users/{$target->id}")->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_the_last_master_cannot_be_deleted(): void
    {
        $lastMaster = $this->authenticatedAsMaster();

        $this->deleteJson("/api/users/{$lastMaster->id}")
            ->assertStatus(409);
        $this->assertDatabaseHas('users', ['id' => $lastMaster->id]);
    }

    public function test_a_master_can_be_deleted_when_another_master_remains(): void
    {
        $this->authenticatedAsMaster();
        $otherMaster = User::factory()->master()->create();

        $this->deleteJson("/api/users/{$otherMaster->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $otherMaster->id]);
    }

    public function test_the_last_masters_role_cannot_be_downgraded(): void
    {
        $lastMaster = $this->authenticatedAsMaster();

        $this->putJson("/api/users/{$lastMaster->id}", ['role' => 'support'])
            ->assertStatus(409);
        $this->assertSame(UserRole::Master, $lastMaster->fresh()->role);
    }

    public function test_a_masters_role_can_be_downgraded_when_another_master_remains(): void
    {
        $this->authenticatedAsMaster();
        $otherMaster = User::factory()->master()->create();

        $this->putJson("/api/users/{$otherMaster->id}", ['role' => 'support'])
            ->assertOk()
            ->assertJsonPath('data.role', 'support');
    }

    public function test_profile_includes_base_fields_and_an_empty_modules_object_with_no_orders(): void
    {
        $this->authenticatedAsSupport();
        $user = User::factory()->create();

        $response = $this->getJson("/api/users/{$user->id}");

        $response->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.modules.ticketing.orders', []);
    }

    public function test_browsing_the_user_list_requires_the_support_role(): void
    {
        $this->authenticated(); // plain "user" role

        $this->getJson('/api/users')->assertForbidden();
    }

    public function test_a_plain_user_can_view_their_own_profile(): void
    {
        $actor = $this->authenticated();

        $this->getJson("/api/users/{$actor->id}")
            ->assertOk()
            ->assertJsonPath('data.email', $actor->email);
    }

    public function test_a_plain_user_cannot_view_someone_elses_profile(): void
    {
        $this->authenticated(); // plain "user" role
        $other = User::factory()->create();

        $this->getJson("/api/users/{$other->id}")->assertForbidden();
    }

    public function test_a_support_user_can_view_someone_elses_profile(): void
    {
        $this->authenticatedAsSupport();
        $other = User::factory()->create();

        $this->getJson("/api/users/{$other->id}")->assertOk();
    }
}
