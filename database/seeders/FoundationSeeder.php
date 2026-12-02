<?php

namespace Database\Seeders;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class FoundationSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Foundation fixtures are only permitted in local/testing environments.');
        }
        DB::transaction(function (): void {
            $users = [];
            foreach (['owner', 'host-a', 'host-b', 'participant'] as $name) {
                $users[$name] = User::firstOrCreate(
                    ['email' => $name.'@trivia.test'],
                    ['name' => ucfirst($name), 'password' => Str::random(64)],
                );
                $users[$name]->forceFill([
                    'email_verified_at' => $users[$name]->email_verified_at ?? now(),
                    'is_system_owner' => $name === 'owner',
                    'can_create_events' => in_array($name, ['host-a', 'host-b'], true),
                ])->save();
            }
            $shared = TriviaEvent::firstOrCreate(
                ['name' => 'M0 shared event', 'created_by' => $users['host-a']->id],
                ['state' => EventState::Draft],
            );
            $private = TriviaEvent::firstOrCreate(
                ['name' => 'M0 host B event', 'created_by' => $users['host-b']->id],
                ['state' => EventState::Draft],
            );
            $shared->hosts()->syncWithoutDetaching([$users['host-a']->id, $users['host-b']->id]);
            $private->hosts()->syncWithoutDetaching([$users['host-b']->id]);
        });
    }
}
