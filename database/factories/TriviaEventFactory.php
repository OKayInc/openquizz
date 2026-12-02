<?php

namespace Database\Factories;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TriviaEvent> */
class TriviaEventFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->sentence(3), 'created_by' => User::factory(), 'state' => EventState::Draft];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (TriviaEvent $event): void {
            $event->hosts()->syncWithoutDetaching([$event->created_by]);
        });
    }
}
