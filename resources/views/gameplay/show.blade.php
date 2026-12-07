@extends('layouts.account')
@section('title', 'Live game · '.$event->name)
@section('content')
<a href="{{ $isHost ? route('events.show', $event) : route('participants.lobby', $event) }}">Back to {{ $isHost ? 'event' : 'lobby' }}</a>
<h1 class="h2 my-4">{{ $event->name }} — Live game</h1>
@if ($isHost)
    <p><a href="{{ route('game.show', $event) }}?display=1" target="_blank" rel="noopener">Open presentation screen</a></p>
@endif
<section class="module-card p-4" id="live-game"
    data-config="{{ json_encode(['stateUrl'=>$stateUrl,'commandUrl'=>$commandUrl,'realtime'=>$realtime,'eventId'=>$event->id,'host'=>$isHost]) }}"
    data-initial="{{ json_encode($snapshot) }}">
    <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
        <span class="badge text-bg-secondary" data-game-state>{{ ucfirst($event->state->value) }}</span>
        <span class="text-secondary" data-game-connection role="status">Connecting…</span>
    </div>
    <p class="small text-secondary" data-round-number>Waiting for the host</p>
    <div data-question-area hidden>
        <h2 class="display-6 text-center text-break" data-question-prompt style="white-space:pre-wrap"></h2>
        <div class="text-center display-4 my-3" data-question-timer aria-live="off"></div>
        <div data-question-images class="d-flex flex-wrap justify-content-center gap-3"></div>
        <div data-question-options class="row g-3 mt-2"></div>
        <div data-question-answer class="alert alert-info mt-3" hidden></div>
    </div>
    <p data-game-message aria-live="polite">The host will start the next question.</p>
    @if ($isHost && !request()->boolean('display'))
        <section class="border-top mt-4 pt-4" aria-label="Host controls">
            <h2 class="h5">Host controls</h2>
            <div class="d-flex flex-wrap gap-2">
                @foreach (['start'=>'Start event','pause'=>'Pause','resume'=>'Resume','open'=>'Open next question','close'=>'Close question','reveal'=>'Reveal answer','void'=>'Void question','complete'=>'Complete event','cancel'=>'Cancel event'] as $action=>$label)
                    <form method="POST" action="{{ $commandUrl }}" data-game-form="{{ $action }}">
                        @csrf
                        <input type="hidden" name="action" value="{{ $action }}">
                        @if ($action === 'open')
                            <label class="form-label" for="next-game-round">Next question</label>
                            <select id="next-game-round" class="form-select mb-2" name="round_id" data-next-round></select>
                        @else
                            <input type="hidden" name="round_id" value="" data-round-id>
                        @endif
                        <button type="submit" class="btn btn-outline-primary" data-game-action="{{ $action }}" disabled>{{ $label }}</button>
                    </form>
                @endforeach
            </div>
            <p class="small text-secondary mt-3 mb-0">Questions are played in their published order. Timers freeze while paused. Answers are never revealed automatically.</p>
        </section>
    @else
        <p class="text-secondary mt-3">Answers and scoring become interactive in M5.</p>
    @endif
</section>
@endsection
