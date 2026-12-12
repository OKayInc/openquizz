@extends('layouts.account')
@section('title', 'Live game · '.$event->name)
@section('content')
@php
    $display = $snapshot['play']['role'] === 'display';
    $host = $isHost && ! $display;
@endphp
<section id="live-game" @if ($display) data-display @endif
    data-config="{{ json_encode(['stateUrl'=>$stateUrl, 'commandUrl'=>$commandUrl, 'playUrl'=>$playUrl, 'realtime'=>$realtime, 'eventId'=>$event->id, 'host'=>$host]) }}"
    data-initial="{{ json_encode($snapshot) }}">
    <div class="game-top">
        <div>
            @unless ($display)
                <a class="small" href="{{ $host ? route('events.show', $event) : route('participants.lobby', $event) }}">← Back to {{ $host ? 'event' : 'lobby' }}</a>
            @endunless
            <h1>{{ $event->name }}</h1>
        </div>
        <div class="game-actions">
            @if ($host)
                <a href="{{ route('game.show', $event) }}?display=1" target="_blank" rel="noopener" class="btn btn-outline-dark">Open presentation screen ↗</a>
            @endif
            <span class="small game-muted" data-game-connection role="status">Connecting…</span>
        </div>
    </div>
    <div class="game-bar">
        <div>
            <div class="eyebrow text-uppercase" data-game-state></div>
            <div data-round-number></div>
        </div>
        <span data-score hidden></span>
        <span class="game-clock" data-question-timer aria-label="Question time remaining"></span>
    </div>
    <noscript>Enable JavaScript to follow this event.</noscript>
    <div class="alert alert-danger mt-2" role="alert" data-error hidden>
        <span data-error-message></span>
        <button type="button" data-retry class="btn btn-outline-danger ms-2" hidden>Retry</button>
    </div>
    <div role="status" data-game-message class="game-note"></div>
    <div class="game-note" data-previous-answer hidden></div>
    <div data-speaking class="game-bar mt-2" hidden>
        <span data-speaker aria-live="polite"></span>
        <span class="game-clock" data-speaking-timer aria-label="Speaking time remaining"></span>
    </div>
    <div data-verdict class="game-note fw-semibold" role="status" hidden></div>
    <div data-winner class="game-note fw-semibold fs-3" role="status" hidden></div>

    @if ($host)
        <section class="game-card" data-turn aria-label="Current buzzer turn" hidden>
            <h2 class="h5 mb-2" data-turn-name></h2>
            <div data-turn-answer hidden></div>
            <div class="game-muted" data-host-key hidden></div>
            <div class="game-actions mt-2" data-turn-actions></div>
        </section>
    @endif
    <section class="game-card" data-question-area hidden>
        <div class="eyebrow text-uppercase game-muted mb-2" data-mode></div>
        <h2 data-question-prompt></h2>
        <div data-question-images class="game-grid"></div>
        @if (! $host && ! $display)
            <button type="button" data-action="buzz" class="btn btn-primary game-buzz mt-3" hidden>Buzz in</button>
        @endif
        <div data-question-options class="game-grid"></div>
        <div data-question-answer class="game-note fw-semibold" hidden></div>
        @if (! $host && ! $display)
            <p class="game-muted mt-2" role="status" data-saved hidden></p>
            <div data-receipt class="game-note" role="status" hidden></div>
            <div data-suggestions hidden class="mt-3">
                <h3 class="h6">Private team suggestions</h3>
                <div data-suggestion-list class="game-actions"></div>
            </div>
            <form id="answer-form" class="mt-3" autocomplete="off" hidden>
                <div data-exact-field>
                    <label for="game-answer" class="form-label fw-semibold" data-answer-label>Your answer</label>
                    <input id="game-answer" name="answer" class="form-control form-control-lg" maxlength="2000" required
                           aria-describedby="answer-help" autocapitalize="off" spellcheck="false">
                </div>
                <div class="game-muted small mt-2" id="answer-help"></div>
                <button type="submit" class="btn btn-primary btn-lg mt-2 w-100" data-send>Submit answer</button>
            </form>
        @endif
    </section>

    @if ($host)
        <section class="game-card" aria-label="Host controls">
            <div class="game-actions">
                <label for="next-game-round" class="visually-hidden">Next question</label>
                <select id="next-game-round" class="form-select w-auto" data-next-round hidden></select>
                @foreach (['start'=>'Start event', 'open'=>'Open question', 'close'=>'Close entries', 'reveal'=>'Reveal answer', 'complete'=>'Complete event', 'pause'=>'Pause', 'resume'=>'Resume', 'void'=>'Void question', 'cancel'=>'Cancel event'] as $action=>$label)
                    <button type="button" data-command="{{ $action }}" hidden
                        class="btn {{ in_array($action, ['cancel', 'void']) ? 'btn-outline-danger' : (in_array($action, ['pause', 'close']) ? 'btn-outline-dark' : 'btn-primary') }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>
            <p class="small game-muted mb-0 mt-2" data-host-hint></p>
            <form class="mt-3" data-reserve autocomplete="off" hidden>
                <h2 class="h5">First place is tied</h2>
                <p>All reserved questions have been used. Add a text question for the tied contestants.</p>
                <label for="reserve-prompt" class="form-label">Tie-breaker question</label>
                <textarea class="form-control mb-2" name="prompt" id="reserve-prompt" rows="2" maxlength="2000" required></textarea>
                <label for="reserve-answer" class="form-label">Correct answer</label>
                <input class="form-control mb-3" id="reserve-answer" name="answer" maxlength="2000" required>
                <button type="submit" class="btn btn-primary">Start tie-breaker</button>
            </form>
        </section>
        <section class="game-card" data-attempts hidden>
            <h2 class="h5" data-entries-title></h2>
            <div data-entries></div>
        </section>
        <section class="game-card" data-rankings hidden>
            <h2 class="h5">Standings</h2>
            <div data-standings></div>
        </section>
        <details class="game-card" data-corrections hidden>
            <summary>Review and correct results</summary>
            <form class="mt-3" data-correct-form>
                <label for="game-review" class="form-label">Attempt</label>
                <select id="game-review" name="attempt_id" class="form-select mb-2" required></select>
                <div data-review-detail class="mb-2"></div>
                <label for="game-reason" class="form-label">Reason for correction</label>
                <input id="game-reason" name="reason" class="form-control mb-2" required maxlength="500">
                <button type="submit" class="btn btn-outline-danger" data-correct-button>Correct result</button>
            </form>
        </details>
        <details class="game-card" data-stats hidden>
            <summary>Participation and response times</summary>
            <p class="small game-muted mt-3">Attempts include entries beyond the scoring cutoff. Timing is in seconds. A dash means no measurement is available.</p>
            <div data-stat-tables></div>
        </details>
    @endif
</section>
@endsection
