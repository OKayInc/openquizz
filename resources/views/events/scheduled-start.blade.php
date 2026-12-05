@if ($event->scheduled_at)
    @php
        $eventZone = $event->timezone ?? 'UTC';
        $eventTimeFirst = $eventTimeFirst ?? false;
        $primaryZone = $eventTimeFirst ? $eventZone : $viewerTimezone;
        $secondaryZone = $eventTimeFirst ? $viewerTimezone : $eventZone;
    @endphp
    <time datetime="{{ $event->scheduled_at->toAtomString() }}">{{ \App\Support\ViewerTime::format($event->scheduled_at, $primaryZone) }}</time>
    @if (($showBothTimes ?? false) && $primaryZone !== $secondaryZone)
        <span class="d-block small text-secondary">
            {{ $eventTimeFirst ? 'Your local time' : 'Event local time' }} ·
            <time datetime="{{ $event->scheduled_at->toAtomString() }}">{{ \App\Support\ViewerTime::format($event->scheduled_at, $secondaryZone) }}</time>
        </span>
    @endif
@else
    {{ $unscheduled ?? 'Time to be announced' }}
@endif
