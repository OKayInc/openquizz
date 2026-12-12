@extends('layouts.account')
@section('title', 'Review · '.$event->name)
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<a href="{{ route('events.show', $event) }}">Back to event</a>
<h1 class="h2 my-4">Review &amp; publish · {{ $event->name }}</h1>
<section class="module-card mb-4">
    <h2 class="h4">Event summary</h2>
    <dl class="row mb-0">
        <dt class="col-sm-4">Status</dt>
        <dd class="col-sm-8">{{ ucfirst($event->state->value) }}</dd>
        <dt class="col-sm-4">Questions</dt>
        <dd class="col-sm-8">{{ $review['question_count'] }}</dd>
        <dt class="col-sm-4">Scheduled start (event local time)</dt>
        <dd class="col-sm-8">@include('events.scheduled-start', ['eventTimeFirst' => true, 'showBothTimes' => true, 'unscheduled' => 'Not specified — manual start'])</dd>
        <dt class="col-sm-4">Visibility</dt>
        <dd class="col-sm-8">{{ str_replace('_', ' ', ucfirst((string) $event->getRawOriginal('visibility'))) }}</dd>
        <dt class="col-sm-4">Admission</dt>
        <dd class="col-sm-8">{{ $event->payment_required ? ($event->admissionPrice() === null || $event->admission_currency === null ? 'Paid — price or currency missing' : $event->admission_currency.' '.$event->admissionPrice()) : 'Free' }}</dd>
        @if ($event->payment_required)
            <dt class="col-sm-4">Deregistration refund policy</dt>
            <dd class="col-sm-8">{{ \App\Domain\Billing\RefundPolicy::termsDescription($event, $viewerTimezone) }}</dd>
        @endif
        <dt class="col-sm-4">Password protection</dt>
        <dd class="col-sm-8">{{ $event->admissionRules()->passwordRequired ? 'Required' : 'Not required' }}</dd>
        <dt class="col-sm-4">Participation / answer mode</dt>
        <dd class="col-sm-8">{{ ucfirst((string) $event->getRawOriginal('participation_mode')) }} / {{ ucfirst((string) $event->getRawOriginal('answer_mode')) }}</dd>
        <dt class="col-sm-4">Direct-answer scoring</dt>
        <dd class="col-sm-8">{{ $event->scoring_mode === 'all' ? 'Score every answer' : 'Stop at the first correct answer' }}</dd>
        @if ($event->getRawOriginal('participation_mode') === 'team')
            <dt class="col-sm-4">Team answers</dt>
            <dd class="col-sm-8">{{ $event->team_answer_mode === 'any' ? 'Any member, first submission counts' : 'Captain only' }}</dd>
        @endif
        <dt class="col-sm-4">First place</dt>
        <dd class="col-sm-8">{{ $event->allow_ties ? 'Shared winners allowed' : 'Tie-breaker required for a tie' }}</dd>
        <dt class="col-sm-4">Buzzer speaking time</dt>
        <dd class="col-sm-8">{{ $event->speaking_seconds }} seconds</dd>
        <dt class="col-sm-4">Event scoring</dt>
        <dd class="col-sm-8">+{{ $event->correct_points }} / −{{ $event->incorrect_penalty }} / 0</dd>
        <dt class="col-sm-4">Default time limit</dt>
        <dd class="col-sm-8">{{ $event->question_time_limit_seconds }} seconds</dd>
        @if ($event->published_at)
            <dt class="col-sm-4">Last published</dt>
            <dd class="col-sm-8">{{ \App\Support\ViewerTime::format($event->published_at, $viewerTimezone, true) }}</dd>
        @endif
    </dl>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <a class="btn btn-outline-primary" href="{{ route('events.questions.index', $event) }}">Question bank</a>
        <a class="btn btn-outline-primary" href="{{ route('events.preview', $event) }}">Audience preview</a>
        @if ($event->state === \App\Domain\Events\EventState::Draft)
            <a class="btn btn-outline-secondary" href="{{ route('events.settings.edit', $event) }}">Configure event</a>
        @endif
    </div>
</section>
<section class="module-card mb-4">
    <h2 class="h4">Publication readiness</h2>
    @if ($review['issues'] === [])
        <div class="alert alert-success mb-0">All configuration checks passed.</div>
    @else
        <div class="alert alert-warning mb-0">
            <p class="fw-semibold">Resolve these issues before publishing:</p>
            <ul class="mb-0">
                @foreach ($review['issues'] as $issue)
                    <li>{{ $issue }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
<section class="module-card">
    <h2 class="h4">Event lifecycle</h2>
    @if ($event->state === \App\Domain\Events\EventState::Draft)
        <p>Publishing locks question content, order and settings. It does not start the game or open registration.</p>
        <form method="POST" action="{{ route('events.publication.change', $event) }}">
            @csrf
            @method('PATCH')
            <button class="btn btn-primary" type="submit" name="action" value="publish" @disabled($review['issues'] !== [])>Publish event</button>
        </form>
    @elseif ($event->state === \App\Domain\Events\EventState::Scheduled)
        <p>The event is published and its configuration is locked. Return it to draft to make changes.</p>
        <form method="POST" action="{{ route('events.publication.change', $event) }}" data-confirm="Return this event to draft and unlock editing?">
            @csrf
            @method('PATCH')
            <button class="btn btn-outline-primary" type="submit" name="action" value="return_to_draft">Return to draft</button>
        </form>
    @else
        <p>No publication transitions are available for this event.</p>
    @endif
    @if (in_array($event->state, [\App\Domain\Events\EventState::Draft, \App\Domain\Events\EventState::Scheduled], true))
        <hr>
        <form method="POST" action="{{ route('events.publication.change', $event) }}" data-confirm="Permanently cancel this event? It cannot be reopened.">
            @csrf
            @method('PATCH')
            <div class="form-check mb-3">
                <input id="confirm-cancellation" class="form-check-input" type="checkbox" name="confirm_cancellation" value="1" required>
                <label for="confirm-cancellation" class="form-check-label">I understand cancellation is permanent.</label>
            </div>
            <button class="btn btn-outline-danger" name="action" value="cancel" type="submit">Cancel event</button>
        </form>
    @endif
</section>
@endsection
