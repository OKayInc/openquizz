<?php

namespace App\Domain\Events;

use App\Models\TriviaEvent;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class EventSchedule
{
    public static function resolveStart(TriviaEvent $event, ?string $localStart, string $timezone, ?string $occurrence): ?CarbonImmutable
    {
        if ($localStart === null) {
            return null;
        }

        $format = 'Y-m-d\TH:i';
        if ($occurrence === null && $timezone === $event->timezone && $localStart === $event->localScheduledStart()?->format($format)) {
            return $event->scheduled_at;
        }

        // Treat the clock reading as a number first. Each nearby offset gives a possible UTC instant.
        $wallClock = CarbonImmutable::createFromFormat('!'.$format, $localStart, 'UTC');
        $zone = new DateTimeZone($timezone);
        $transitions = $zone->getTransitions($wallClock->subDays(2)->timestamp, $wallClock->addDays(2)->timestamp);
        $matches = [];
        foreach (array_unique(array_column($transitions, 'offset')) as $offset) {
            $instant = $wallClock->subSeconds($offset);
            if ($instant->setTimezone($zone)->format($format) === $localStart) {
                $matches[] = $instant;
            }
        }

        if ($matches === []) {
            throw ValidationException::withMessages(['scheduled_at' => "That local time does not exist in {$timezone} because the clocks move forward. Choose another time."]);
        }
        if (count($matches) === 1) {
            return $matches[0];
        }

        sort($matches);

        return match ($occurrence) {
            'first' => $matches[0],
            'second' => $matches[1],
            default => throw ValidationException::withMessages(['scheduled_occurrence' => "That local time occurs twice in {$timezone}. Choose the first or second occurrence."]),
        };
    }
}
