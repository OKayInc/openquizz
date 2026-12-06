@extends('layouts.account')
@section('title', 'Event registration')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
@if ($publicEvent)
    <a href="{{ route('participants.show', $event) }}">Back to event</a>
@else
    <a href="{{ route('dashboard') }}">Back to dashboard</a>
@endif
<h1 class="h2 my-4">{{ $event->name }}</h1>
<section class="module-card">
    @if ($event->scheduled_at)
        <p><strong>Scheduled start</strong> @include('events.scheduled-start')</p>
    @endif
    @if ($conflictMessage !== null)
        <p class="alert alert-info">{{ $conflictMessage }}</p>
    @endif
    @if ($registrationId !== null && $conflictMessage === null)
        <h2 class="h4">You are registered</h2>
        <p>Open your lobby to {{ $event->participation_mode === \App\Domain\Participants\ParticipationMode::Team ? 'create or join a team, ' : '' }}check in and see event updates.</p>
        <a class="btn btn-primary mb-4" href="{{ route('participants.lobby', $event) }}">Open participant lobby</a>
    @endif
    @if ($registrationId !== null)
        <form method="POST" action="{{ route('participants.destroy', $event) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="registration_id" value="{{ $registrationId }}">
            @if ($event->payment_required)
                <input type="hidden" name="refund_quote" value="{{ \App\Domain\Billing\RefundPolicy::quote($event, $refundAsOf) }}">
                <p>{{ \App\Domain\Billing\RefundPolicy::termsDescription($event, $viewerTimezone) }}</p>
                <p>{{ \App\Domain\Billing\RefundPolicy::notice($event, $refundAsOf) }}</p>
            @endif
            <div class="form-check mb-3">
                <input id="confirm_withdrawal" name="confirm_withdrawal" value="1" type="checkbox" class="form-check-input" required>
                <label for="confirm_withdrawal" class="form-check-label">I want to withdraw my registration.</label>
            </div>
            <button class="btn btn-outline-danger">Withdraw registration</button>
        </form>
    @elseif ($conflictMessage === null)
        <h2 class="h4">{{ $event->participation_mode === \App\Domain\Participants\ParticipationMode::Team ? 'Register for a team event' : 'Register as an individual' }}</h2>
        <p>You will be registered as {{ auth()->user()->name }}.</p>
        @if ($event->participation_mode === \App\Domain\Participants\ParticipationMode::Team)<p>After registration, create a team or join one from your participant lobby.</p>@endif
        <form method="POST" action="{{ route('participants.store', $event) }}">
            @csrf
            @if ($event->admissionRules()->passwordRequired)
                <label for="password" class="form-label">Event password</label>
                <input type="password" id="password" name="password" maxlength="72" required autocomplete="off" class="form-control mb-3">
            @endif
            <button class="btn btn-primary">Register for event</button>
        </form>
    @endif
</section>
@endsection
