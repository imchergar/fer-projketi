<?php

namespace Tests\Feature\Core;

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

    public function test_it_creates_a_user(): void
    {
        $this->authenticated();

        $response = $this->postJson('/api/users', [
            'name' => 'Ana Anić',
            'email' => 'ana@example.com',
            'password' => 'password123',
        ]);

        $response->assertCreated()->assertJsonPath('data.email', 'ana@example.com');
        $this->assertDatabaseHas('users', ['email' => 'ana@example.com']);
    }

    public function test_it_rejects_duplicate_email(): void
    {
        $this->authenticated();
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/users', [
            'name' => 'Netko',
            'email' => 'taken@example.com',
            'password' => 'password123',
        ])->assertUnprocessable();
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
        $this->authenticated();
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
        $this->authenticated();
        $user = User::factory()->create();

        $this->deleteJson("/api/users/{$user->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_profile_includes_base_fields_and_an_empty_modules_object_with_no_orders(): void
    {
        $this->authenticated();
        $user = User::factory()->create();

        $response = $this->getJson("/api/users/{$user->id}");

        $response->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.modules.ticketing.orders', []);
    }
}
