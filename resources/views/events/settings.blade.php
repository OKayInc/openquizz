@extends('layouts.account')
@section('title', 'Configure '.$event->name)
@section('content')
@php
    $viewerTimezone = \App\Support\ViewerTime::zone(request());
    $eventTimezone = $event->timezone ?? 'UTC';
    $savedStart = $event->scheduled_at?->setTimezone($eventTimezone)->format('Y-m-d\TH:i');
    $startInput = old('scheduled_at', $savedStart);
    $occurrence = old('scheduled_occurrence');
@endphp
<a href="{{ route('events.show', $event) }}">Back to event</a>
<h1 class="h2 my-4">Configure {{ $event->name }}</h1>
<p class="text-secondary">Edit settings before publishing. Only checked-in participants can compete.</p>
<form method="POST" action="{{ route('events.settings.update', $event) }}">
    @csrf
    @method('PATCH')
    <section class="module-card mb-4">
        <h2 class="h4">Event details</h2>
        <label for="description" class="form-label">Description</label>
        <textarea id="description" name="description" class="form-control mb-3" rows="5" maxlength="10000">{{ old('description', $event->description) }}</textarea>
        <div class="row g-3">
            <div class="col-md-6">
                <label for="timezone" class="form-label">Event time zone</label>
                <select id="timezone" name="timezone" class="form-select" required>
                    <option value="">Choose a time zone</option>
                    @foreach ($timezones as $timezone)
                        <option value="{{ $timezone }}" @selected(old('timezone', $eventTimezone) === $timezone)>{{ $timezone }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label for="scheduled_at" class="form-label">Scheduled start (event local time)</label>
                <input id="scheduled_at" type="datetime-local" name="scheduled_at" class="form-control" aria-describedby="start-help" value="{{ is_string($startInput) ? $startInput : '' }}">
                <div id="start-help" class="form-text">Enter the date and time in the selected event time zone. Changing the zone interprets the time shown in the new zone. The host starts the game manually.</div>
            </div>
        </div>
        <details class="mt-3" @if ($errors->has('scheduled_occurrence') || $occurrence) open @endif>
            <summary>When the clock repeats the start time</summary>
            @if ($event->scheduled_at)
                <p class="mt-2 mb-0"><strong>Currently saved start</strong> @include('events.scheduled-start', ['eventTimeFirst' => true])</p>
            @endif
            <label for="scheduled_occurrence" class="form-label mt-2">Which occurrence?</label>
            <select id="scheduled_occurrence" name="scheduled_occurrence" class="form-select">
                <option value="">Choose if needed</option>
                <option value="first" @selected($occurrence === 'first')>First occurrence (earlier)</option>
                <option value="second" @selected($occurrence === 'second')>Second occurrence (later)</option>
            </select>
        </details>
    </section>
    <section class="module-card mb-4">
        <h2 class="h4">Admission</h2>
        <div class="row g-3">
            <div class="col-md-6">
                <label for="visibility" class="form-label">Visibility</label>
                <select id="visibility" name="visibility" class="form-select">
                    <option value="public" @selected(old('visibility', $event->visibility->value) === 'public')>Public</option>
                    <option value="invitation_only" @selected(old('visibility', $event->visibility->value) === 'invitation_only')>Invitation only</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="payment_required" class="form-label">Admission fee</label>
                <select id="payment_required" name="payment_required" class="form-select">
                    <option value="0" @selected(! old('payment_required', $event->payment_required))>Free</option>
                    <option value="1" @selected(old('payment_required', $event->payment_required))>Payment required</option>
                </select>
                <div class="form-text">Paid events need a positive price and currency before publication. Payment collection is not active yet.</div>
            </div>
            <div class="col-md-6">
                <label for="admission_price" class="form-label">Admission price</label>
                <input id="admission_price" name="admission_price" type="text" inputmode="decimal" class="form-control" maxlength="9" placeholder="15.00" value="{{ old('admission_price', $event->admissionPrice()) }}">
                <div class="form-text">For paid events only. Use a decimal point and up to two decimal places.</div>
            </div>
            <div class="col-md-6">
                <label for="admission_currency" class="form-label">Currency</label>
                <select id="admission_currency" name="admission_currency" class="form-select">
                    <option value="">Choose currency</option>
                    @foreach (\App\Domain\Billing\AdmissionPrice::CURRENCIES as $currency)
                        <option value="{{ $currency }}" @selected(old('admission_currency', $event->admission_currency ?? 'CAD') === $currency)>{{ $currency }}</option>
                    @endforeach
                </select>
                <div class="form-text">Free events clear price and currency when saved.</div>
            </div>
            <div class="col-md-6">
                <label for="refund_policy" class="form-label">Deregistration refund policy</label>
                <select id="refund_policy" name="refund_policy" class="form-select">
                    <option value="">Choose a policy for paid admission</option>
                    @foreach (\App\Domain\Billing\RefundPolicy::cases() as $policy)
                        <option value="{{ $policy->value }}" @selected(old('refund_policy', $event->refund_policy) === $policy->value)>{{ $policy->label() }}</option>
                    @endforeach
                </select>
                <div class="form-text">Choose before publishing a paid event. This applies to participant withdrawals and host removals.</div>
            </div>
            <div class="col-md-6">
                <label for="password_required" class="form-label">Password protection</label>
                <select id="password_required" name="password_required" class="form-select">
                    <option value="0" @selected(! old('password_required', $event->admissionRules()->passwordRequired))>Not required</option>
                    <option value="1" @selected(old('password_required', $event->admissionRules()->passwordRequired))>Required</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="event-password" class="form-label">Event password</label>
                <input id="event-password" type="password" name="password" class="form-control" autocomplete="new-password" minlength="8" maxlength="72">
                <div class="form-text">{{ $event->admissionRules()->passwordRequired ? 'Leave blank to keep the current password, or disable protection to remove it.' : 'Enter a password when enabling protection.' }} Free and paid events may both be protected.</div>
            </div>
            @include('events.refund-editor')
        </div>
    </section>
    <section class="module-card mb-4">
        <h2 class="h4">Gameplay</h2>
        <div class="row g-3">
            <div class="col-md-6">
                <label for="participation_mode" class="form-label">Participants</label>
                <select id="participation_mode" name="participation_mode" class="form-select">
                    <option value="individual" @selected(old('participation_mode', $event->participation_mode->value) === 'individual')>Individuals</option>
                    <option value="team" @selected(old('participation_mode', $event->participation_mode->value) === 'team')>Teams</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="answer_mode" class="form-label">Default answer mode</label>
                <select id="answer_mode" name="answer_mode" class="form-select">
                    <option value="buzzer" @selected(old('answer_mode', $event->answer_mode->value) === 'buzzer')>Buzzer</option>
                    <option value="direct" @selected(old('answer_mode', $event->answer_mode->value) === 'direct')>Direct answer</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="team_answer_mode" class="form-label">Who answers in team events?</label>
                <select id="team_answer_mode" name="team_answer_mode" class="form-select">
                    <option value="any" @selected(old('team_answer_mode', $event->team_answer_mode) === 'any')>Any member, first submission counts</option>
                    <option value="captain" @selected(old('team_answer_mode', $event->team_answer_mode) === 'captain')>Captain only, teammates can suggest answers</option>
                </select>
                <div class="form-text">Participant creators captain their teams by default. Hosts can designate a captain on the roster.</div>
            </div>
            <div class="col-md-6">
                <label for="scoring_mode" class="form-label">Direct-answer scoring</label>
                <select id="scoring_mode" name="scoring_mode" class="form-select">
                    <option value="all" @selected(old('scoring_mode', $event->scoring_mode) === 'all')>Score every submitted answer</option>
                    <option value="first" @selected(old('scoring_mode', $event->scoring_mode) === 'first')>Stop after the first correct answer</option>
                </select>
                <div class="form-text">In first-correct mode, earlier wrong answers lose points. Later answers score zero. Edits change the submission order.</div>
            </div>
            <div class="col-md-6">
                <label for="allow_ties" class="form-label">Tied for first place</label>
                <select id="allow_ties" name="allow_ties" class="form-select">
                    <option value="1" @selected(old('allow_ties', $event->allow_ties))>Allow shared winners</option>
                    <option value="0" @selected(! old('allow_ties', $event->allow_ties))>Play a tie-breaker</option>
                </select>
                <div class="form-text">Reserve tie-breaker questions in the question bank. Only the tied leaders play.</div>
            </div>
            <div class="col-md-6">
                <label for="speaking_seconds" class="form-label">Buzzer speaking time (seconds)</label>
                <input id="speaking_seconds" name="speaking_seconds" type="number" class="form-control" min="1" max="3600" required value="{{ old('speaking_seconds', $event->speaking_seconds) }}">
                <div class="form-text">Starts when the host grants the turn. A timeout counts as a wrong answer.</div>
            </div>
            <div class="col-md-4">
                <label for="correct_points" class="form-label">Correct answer (+ points)</label>
                <input id="correct_points" type="number" name="correct_points" class="form-control" min="1" max="999999" required value="{{ old('correct_points', $event->correct_points) }}">
            </div>
            <div class="col-md-4">
                <label for="incorrect_penalty" class="form-label">Incorrect answer (points deducted)</label>
                <input id="incorrect_penalty" type="number" name="incorrect_penalty" class="form-control" min="2" max="1000000" required value="{{ old('incorrect_penalty', $event->incorrect_penalty) }}">
            </div>
            <div class="col-md-4">
                <label for="question_time_limit_seconds" class="form-label">Answer time limit (seconds)</label>
                <input id="question_time_limit_seconds" type="number" name="question_time_limit_seconds" class="form-control" min="1" max="3600" required value="{{ old('question_time_limit_seconds', $event->question_time_limit_seconds) }}">
            </div>
        </div>
        <div class="form-text mt-3">The incorrect-answer penalty must be greater than the correct-answer reward. Unanswered questions score zero.</div>
    </section>
    <button class="btn btn-primary" type="submit">Save settings</button>
    <a class="btn btn-outline-secondary" href="{{ route('events.show', $event) }}">Back</a>
</form>
@endsection
