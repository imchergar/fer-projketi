<?php

namespace Modules\Ticketing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ticketing\Models\Event;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    protected $model = Event::class;

    public function definition(): array
    {
        return [
            'name' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'starts_at' => fake()->dateTimeBetween('+1 week', '+3 months'),
            'price' => fake()->randomFloat(2, 10, 150),
            'capacity' => fake()->numberBetween(20, 200),
            'tickets_sold' => 0,
        ];
    }

    public function soldOutExceptOne(): static
    {
        return $this->state(fn (array $attributes) => [
            'capacity' => 10,
            'tickets_sold' => 9,
        ]);
    }
}
