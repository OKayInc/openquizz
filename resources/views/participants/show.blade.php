@extends('layouts.account')
@section('title', $event->name)
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<a href="{{ route('participants.index') }}">All public events</a>
<h1 class="h2 my-4">{{ $event->name }}</h1>
<section class="module-card">
    @if ($event->description)
        <p class="text-break" style="white-space: pre-wrap">{{ $event->description }}</p>
    @endif
    <dl>
        <dt>Scheduled start (your time)</dt>
        <dd>@include('events.scheduled-start', ['showBothTimes' => true])</dd>
        <dt>Participation</dt>
        <dd>{{ ucfirst($event->participation_mode->value) }}</dd>
        <dt>Admission</dt>
        <dd>{{ $event->payment_required ? $event->admission_currency.' '.$event->admissionPrice() : 'Free' }}</dd>
        @if ($event->payment_required)
            <dt>Refund policy</dt>
            <dd>{{ \App\Domain\Billing\RefundPolicy::termsDescription($event, $viewerTimezone) }}</dd>
            <dt>Refund if you deregister now</dt>
            <dd>{{ \App\Domain\Billing\RefundPolicy::notice($event) }}</dd>
        @endif
        <dt>Event password</dt>
        <dd>{{ $event->admissionRules()->passwordRequired ? 'Required' : 'Not required' }}</dd>
    </dl>
    @if ($conflictMessage !== null)
        <p class="alert alert-info">{{ $conflictMessage }}</p>
    @endif
    @if ($registered)
        @if ($conflictMessage === null)<a class="btn btn-primary" href="{{ route('participants.lobby', $event) }}">Open participant lobby</a>@endif
        <a class="btn btn-outline-primary" href="{{ route('participants.form', $event) }}">Manage my registration</a>
    @elseif ($available && $conflictMessage === null)
        <a class="btn btn-primary" href="{{ route('participants.form', $event) }}">Continue to registration</a>
        @guest
            <p class="small text-secondary mt-3 mb-0">Sign in or create and verify an account to register.</p>
        @endguest
    @elseif ($event->payment_required)
        <p class="alert alert-info mb-0">Paid registration is not available yet.</p>
    @elseif (! $available)
        <p class="alert alert-info mb-0">Registration is not available for this event.</p>
    @endif
</section>
@endsection
