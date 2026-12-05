@extends('layouts.account')
@section('title', 'Deregister all participants')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<a href="{{ route('events.show', $event) }}#participants">Back to roster</a>
<h1 class="h2 my-4">Deregister all participants</h1>
<section class="module-card">
    <h2 class="h4">{{ $event->name }}</h2>
    @if ($preview['count'] > 0)
        <p>This will remove all {{ $preview['count'] }} {{ \Illuminate\Support\Str::plural('registration', $preview['count']) }} from this event.</p>
        @if ($event->payment_required)
            @if ($event->scheduled_at)
                <p><strong>Scheduled start</strong> @include('events.scheduled-start')</p>
            @endif
            <p>{{ \App\Domain\Billing\RefundPolicy::termsDescription($event, $viewerTimezone) }}</p>
            <p>{{ \App\Domain\Billing\RefundPolicy::notice($event, $refundAsOf) }}</p>
        @endif
        <form method="POST" action="{{ route('events.registrations.clear', $event) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="snapshot" value="{{ $preview['snapshot'] }}">
            <div class="form-check mb-3">
                <input id="confirm-removal" class="form-check-input" type="checkbox" name="confirm_removal" value="1" required>
                <label for="confirm-removal" class="form-check-label">I want to deregister everyone listed for this event.</label>
            </div>
            <button class="btn btn-danger">Deregister all participants</button>
        </form>
    @else
        <p class="mb-0">This event has no registered participants.</p>
    @endif
</section>
@endsection
