@extends('layouts.account')
@section('title', 'Dashboard')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<h1 class="h2 mb-4">Dashboard</h1>
<p class="text-break">Welcome, {{ auth()->user()->name }}.</p>
<nav class="d-flex flex-wrap gap-2 mb-4" aria-label="Statistics and questions">
    <a class="btn btn-outline-primary" href="{{ route('statistics.index') }}">My statistics</a>
    @if (\App\Domain\Questions\QuestionCatalogue::canBrowse(auth()->user()))
        <a class="btn btn-outline-primary" href="{{ route('catalogue.index') }}">Question catalogue</a>
    @endif
    @can('access-system')
        <a class="btn btn-outline-primary" href="{{ route('system.statistics') }}">Platform statistics</a>
    @endcan
</nav>
<section id="my-registrations" class="module-card mb-4">
    <h2>My registrations</h2>
    <div class="list-group list-group-flush">
        @forelse ($registeredEvents as $event)
            <div class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div class="text-break">{{ $event->name }} <span class="badge text-bg-light">{{ ucfirst($event->state->value) }}</span></div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary btn-sm" href="{{ route('participants.lobby', $event) }}">Open lobby</a>
                    @if ($event->state === \App\Domain\Events\EventState::Scheduled)<a class="btn btn-outline-secondary btn-sm" href="{{ route('participants.form', $event) }}">Manage registration</a>@endif
                </div>
            </div>
        @empty
            <p class="text-secondary">No registrations.</p>
        @endforelse
    </div>
    {{ $registeredEvents->links() }}
</section>
@include('participants.paid-deregistrations', ['nameHeading' => 'Event', 'nameRelation' => 'event'])
@if ($invitations->isNotEmpty())
    <section class="module-card mb-4">
        <h2>Co-host invitations</h2>
        @foreach ($invitations as $invitation)
            <div class="border-top py-3">
                <h3>{{ $invitation->event->name }}</h3>
                <p class="small text-secondary">Expires {{ \App\Support\ViewerTime::format($invitation->expires_at, $viewerTimezone, true) }}</p>
                <div class="d-flex gap-2">
                    <form method="POST" action="{{ route('invitations.accept', $invitation) }}">
                        @csrf
                        <button class="btn btn-primary">Accept</button>
                    </form>
                    <form method="POST" action="{{ route('invitations.decline', $invitation) }}">
                        @csrf
                        <button class="btn btn-outline-secondary">Decline</button>
                    </form>
                </div>
            </div>
        @endforeach
    </section>
@endif
@if (auth()->user()->mayCreateEvents())
    <section class="module-card mb-4">
        <h2>Create a draft event</h2>
        <form method="POST" action="{{ route('events.store') }}" class="d-flex flex-wrap align-items-end gap-3">
            @csrf
            <div class="flex-grow-1">
                <label for="name" class="form-label">Event name</label>
                <input id="name" name="name" class="form-control" maxlength="255" required value="{{ old('name') }}">
            </div>
            <button class="btn btn-primary">Create event</button>
        </form>
    </section>
@endif
<section class="module-card">
    <h2>{{ auth()->user()->is_system_owner ? 'All events' : 'Events you host' }}</h2>
    <div class="list-group list-group-flush">
        @forelse ($events as $event)
            <a class="list-group-item list-group-item-action d-flex justify-content-between" href="{{ route('events.show', $event) }}">
                <span class="text-break">{{ $event->name }}</span><span class="text-secondary">{{ ucfirst($event->state->value) }}</span>
            </a>
        @empty
            <p class="text-secondary">You do not manage any events yet.</p>
        @endforelse
    </div>
    <div class="mt-3">{{ $events->links() }}</div>
</section>
@endsection
