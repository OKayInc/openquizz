@extends('layouts.account')
@section('title', 'Participant invitation')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<h1 class="h2 mb-4">Participant invitation</h1>
<section class="module-card">
    <h2>{{ $event->name }}</h2>
    @if ($event->scheduled_at)
        <p><strong>Scheduled start (your time)</strong> @include('events.scheduled-start', ['showBothTimes' => true])</p>
    @endif
    <p>Register as {{ auth()->user()->name }}. This invitation expires {{ \App\Support\ViewerTime::format($invitation->expires_at, $viewerTimezone) }}.</p>
    @if ($event->participation_mode === \App\Domain\Participants\ParticipationMode::Team)<p>After accepting, create or join a team from your participant lobby.</p>@endif
    <form method="POST" action="{{ $invitation->reviewUrl() }}">
        @csrf
        @if ($event->admissionRules()->passwordRequired)
            <label for="password" class="form-label">Event password</label>
            <input id="password" type="password" name="password" maxlength="72" required autocomplete="off" class="form-control mb-3">
        @endif
        <button class="btn btn-primary">Accept invitation and register</button>
    </form>
</section>
@endsection
