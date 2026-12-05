@extends('layouts.account')
@section('title', 'Find an event')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<h1 class="h2 mb-4">Find a trivia event</h1>
<p class="text-secondary">Start times are shown in <strong>{{ $viewerTimezone }}</strong>.</p>
<div class="d-grid gap-3">
    @forelse ($events as $event)
        <section class="module-card">
            <h2 class="h4"><a href="{{ route('participants.show', $event) }}">{{ $event->name }}</a></h2>
            <p>@include('events.scheduled-start')</p>
            <p class="mb-0">{{ ucfirst($event->participation_mode->value) }} · {{ $event->payment_required ? $event->admission_currency.' '.$event->admissionPrice() : 'Free' }}</p>
        </section>
    @empty
        <p>No public events are available.</p>
    @endforelse
</div>
<div class="mt-3">{{ $events->links() }}</div>
@endsection
