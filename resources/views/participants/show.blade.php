@extends('layouts.account')
@section('title', $event->name)
@section('content')
<a href="{{ route('participants.index') }}">All public events</a>
<h1 class="h2 my-4">{{ $event->name }}</h1>
<section class="module-card">
    @if ($event->description)
        <p class="text-break" style="white-space: pre-wrap">{{ $event->description }}</p>
    @endif
    <dl>
        <dt>Scheduled start</dt>
        <dd>{{ $event->scheduled_at ? $event->scheduled_at->format('Y-m-d H:i').' UTC' : 'Time to be announced' }}</dd>
        <dt>Participation</dt>
        <dd>{{ ucfirst($event->participation_mode->value) }}</dd>
        <dt>Admission</dt>
        <dd>{{ $event->payment_required ? $event->admission_currency.' '.$event->admissionPrice() : 'Free' }}</dd>
        <dt>Event password</dt>
        <dd>{{ $event->admissionRules()->passwordRequired ? 'Required' : 'Not required' }}</dd>
    </dl>
    @if ($conflictMessage !== null)
        <p class="alert alert-info">{{ $conflictMessage }}</p>
        @if ($canWithdraw)
            <a class="btn btn-outline-primary" href="{{ route('participants.form', $event) }}">Review existing registration</a>
        @endif
    @elseif ($available)
        <a class="btn btn-primary" href="{{ route('participants.form', $event) }}">Continue to registration</a>
        @guest
            <p class="small text-secondary mt-3 mb-0">Sign in or create and verify an account to register.</p>
        @endguest
    @elseif ($event->payment_required)
        <p class="alert alert-info mb-0">Paid registration is not available yet.</p>
    @else
        <p class="alert alert-info mb-0">Team registration is not available yet.</p>
    @endif
</section>
@endsection
