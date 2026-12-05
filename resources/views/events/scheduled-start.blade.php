@php($start = $event->localScheduledStart())
@if ($start)
    <time datetime="{{ $start->toAtomString() }}">{{ $start->format('Y-m-d H:i e') }} (UTC{{ $start->format('P') }})</time>
@else
    {{ $unscheduled ?? 'Time to be announced' }}
@endif
