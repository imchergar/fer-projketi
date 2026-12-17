<?php

namespace Tests\Feature\Ticketing;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ticketing\Models\Event;
use Tests\TestCase;

/**
 * Browsing events is intentionally public (no account needed), same as any
 * real ticketing site - see modules/Ticketing/routes/api.php. Buying is
 * still gated: see TicketPurchaseConcurrencyTest / AuthTest.
 */
class PublicEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_anyone_can_list_events_without_authenticating(): void
    {
        Event::factory()->count(3)->create();

        $this->getJson('/api/events')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_anyone_can_view_a_single_event_without_authenticating(): void
    {
        $event = Event::factory()->create(['name' => 'Javni koncert']);

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Javni koncert');
    }

    public function test_purchasing_still_requires_authentication(): void
    {
        $event = Event::factory()->create();

        $this->postJson("/api/events/{$event->id}/purchase", ['quantity' => 1])
            ->assertUnauthorized();
    }

    public function test_events_cannot_be_created_through_the_api_even_by_a_master(): void
    {
        $master = User::factory()->create(['role' => UserRole::Master]);

        $this->actingAs($master, 'sanctum')->postJson('/api/events', [
            'name' => 'Should fail',
            'starts_at' => now()->addWeek()->toIso8601String(),
            'price' => 10,
            'capacity' => 10,
        ])->assertStatus(405);

        $this->assertSame(0, Event::count());
    }
}
