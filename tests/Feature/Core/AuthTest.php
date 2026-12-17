<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_rejects_unauthenticated_requests(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
    }

    public function test_an_unauthenticated_request_without_an_accept_header_still_gets_a_clean_401(): void
    {
        // Regression test: a bare request (e.g. a browser navigation, or
        // any client that doesn't send "Accept: application/json") used to
        // crash with a 500 "Route [login] not defined" instead of a 401,
        // because this is a pure API with no web login route to redirect
        // an unauthenticated visitor to. See bootstrap/app.php.
        $this->get('/api/users')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_anyone_can_self_register_without_being_logged_in(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Ana Anić',
            'email' => 'ana@example.com',
            'password' => 'password123',
        ]);

        $response->assertCreated()->assertJsonStructure(['data' => ['user', 'token']]);
        $this->assertDatabaseHas('users', ['email' => 'ana@example.com']);
    }

    public function test_registration_is_distinct_from_the_admin_only_user_creation_endpoint(): void
    {
        // POST /users is the CRM-operator CRUD endpoint and stays behind
        // auth:sanctum - self-registration must not reuse it.
        $this->postJson('/api/users', [
            'name' => 'Ana Anić',
            'email' => 'ana@example.com',
            'password' => 'password123',
        ])->assertUnauthorized();
    }

    public function test_registration_rejects_a_duplicate_email(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/register', [
            'name' => 'Netko',
            'email' => $user->email,
            'password' => 'password123',
        ])->assertUnprocessable();
    }

    public function test_user_can_log_in_and_receive_a_token(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password123')]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertOk()->assertJsonStructure(['data' => ['user', 'token']]);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password123')]);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    public function test_authenticated_user_can_access_protected_route(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_login_is_rate_limited_after_repeated_failures(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password123')]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        // The 6th attempt within a minute, for the same email, is
        // throttled - brute-forcing a known email can't just keep trying
        // forever (RateLimiter::for('login') in AppServiceProvider).
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_registration_is_rate_limited_after_repeated_attempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/register', [
                'name' => 'Spam Bot',
                'email' => "spam{$i}@example.com",
                'password' => 'password123',
            ])->assertCreated();
        }

        // Same IP, 6th registration within a minute - throttled regardless
        // of email, so mass account creation can't just rotate emails.
        $this->postJson('/api/register', [
            'name' => 'Spam Bot',
            'email' => 'spam-overflow@example.com',
            'password' => 'password123',
        ])->assertStatus(429);
    }

    public function test_being_rate_limited_returns_a_clean_message_with_no_debug_trace(): void
    {
        // Regression test: Laravel's default handler renders a throttled
        // request as the hardcoded English "Too Many Attempts." plus a
        // full stack trace and server file paths when APP_DEBUG=true (the
        // normal local setting) - verified live before this fix. A 429 is
        // routine, expected behavior, not a bug to debug, so it gets the
        // same clean treatment as AuthenticationException (bootstrap/app.php).
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'trace-test@example.com', 'password' => 'wrong']);
        }

        $response = $this->postJson('/api/login', ['email' => 'trace-test@example.com', 'password' => 'wrong']);

        $response->assertStatus(429);
        $response->assertJsonMissingPath('exception');
        $response->assertJsonMissingPath('trace');
        $response->assertJsonMissingPath('file');
        $this->assertSame(['message'], array_keys($response->json()));
    }

    public function test_validation_errors_are_in_croatian_not_the_laravel_default_english(): void
    {
        // Regression test for APP_LOCALE: custom rules (OIB, card number)
        // were already Croatian, but built-in rules like "required"/
        // "email"/"min" silently default to English regardless of the
        // rest of the app's language unless lang/hr/validation.php exists
        // and APP_LOCALE is set to use it.
        $response = $this->postJson('/api/register', [
            'email' => 'not-an-email',
            'password' => 'short',
        ]);

        $response->assertUnprocessable();
        $this->assertStringContainsString('obavezno', $response->json('errors.name.0'));
        $this->assertStringNotContainsString('field is required', $response->json('errors.name.0'));
    }
}
