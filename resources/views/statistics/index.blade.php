@extends('layouts.account')
@section('title', 'My statistics')
@section('content')
@php($scope = $teams ? 'team' : 'personal')
@php($selected = $eventId ? $history->first() : null)
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <h1 class="h2 mb-0">My statistics</h1>
    <nav class="d-flex gap-2" aria-label="Statistics view">
        <a href="{{ route('statistics.index', ['event' => $eventId]) }}"
            class="btn {{ $teams ? 'btn-outline-secondary' : 'btn-primary' }}" @unless ($teams) aria-current="page" @endunless>My answers</a>
        @if (! $selected || $selected['team'] !== null)
            <a href="{{ route('statistics.index', ['scope' => 'team', 'event' => $eventId]) }}"
                class="btn {{ $teams ? 'btn-primary' : 'btn-outline-secondary' }}" @if ($teams) aria-current="page" @endif>My teams</a>
        @endif
    </nav>
</div>
@if ($selected)
    <p><a href="{{ route('statistics.index', ['scope' => $scope]) }}">All my events</a></p>
    <h2 class="text-break">{{ $selected['name'] }}</h2>
    <p class="text-break">
        {{ $selected['team'] ?? 'Individual' }} · Place {{ $selected['place'] }} ·
        {{ $selected['score'] }} final points · {{ \App\Support\ViewerTime::format($selected['completed_at'], $timezone) }}
    </p>
@endif
@if (! $events)
    <section class="module-card p-3 p-md-4">
        <h2>No results yet</h2>
        <p>Your {{ $teams ? 'team ' : '' }}results appear when the host completes a game in which you were eligible to play at least one revealed question.</p>
        <a href="{{ route('participants.index') }}">Find an event</a>
    </section>
@else
    <p class="text-secondary">
        @if ($teams)
            Team answers and points for the questions you were eligible to play. Final scores include the whole game.
        @else
            Only official answers and buzzes you made count toward your points and accuracy. Event wins include team and shared victories.
        @endif
    </p>
    <section class="foundation-card p-3 p-md-4 mb-4" aria-label="Performance summary">
        <dl class="row row-cols-2 row-cols-md-4 g-3 mb-0">
            <div class="col text-break">
                <dt>Accuracy</dt>
                <dd class="h2 mb-1">{{ $overall->accuracy() === null ? '—' : $overall->accuracy().'%' }}</dd>
                <dd class="mb-0">{{ $overall->correct }} of {{ $overall->judged() }} judged</dd>
            </div>
            <div class="col text-break">
                <dt>Participation</dt>
                <dd class="h2 mb-1">{{ $overall->participation() }}%</dd>
                <dd class="mb-0">{{ $overall->attempts }} of {{ $overall->seen }} seen</dd>
            </div>
            <div class="col text-break">
                <dt>{{ $teams ? 'Team points' : 'My points' }}</dt>
                <dd class="h2 mb-1">{{ number_format($overall->points) }}</dd>
                <dd class="mb-0">{{ $overall->submitted }} {{ Str::plural('submission', $overall->submitted) }}</dd>
            </div>
            <div class="col text-break">
                <dt>Win rate</dt>
                <dd class="h2 mb-1">{{ $win_rate }}%</dd>
                <dd class="mb-0">{{ $wins }} of {{ $events }} {{ Str::plural('event', $events) }} won</dd>
            </div>
        </dl>
    </section>
    <div class="row g-3 mb-4">
        <div class="col-lg-7">
            <section class="module-card p-3 p-md-4 h-100">
                <h2>Question results</h2>
                <dl class="row text-center mb-0">
                    <div class="col-6 col-sm-3"><dt>Correct</dt><dd class="h4">{{ $overall->correct }}</dd></div>
                    <div class="col-6 col-sm-3"><dt>Wrong</dt><dd class="h4">{{ $overall->wrong }}</dd></div>
                    <div class="col-6 col-sm-3"><dt>Skipped</dt><dd class="h4">{{ $overall->attempts - $overall->judged() }}</dd></div>
                    <div class="col-6 col-sm-3"><dt>No attempt</dt><dd class="h4">{{ $overall->seen - $overall->attempts }}</dd></div>
                </dl>
                <p class="text-secondary mb-1">Each eligible question counts once. A buzz or direct entry counts as participation. A submitted or spoken answer counts as a submission. An attempt is skipped when an earlier correct answer ends scoring.</p>
                @if ($suggestions)
                    <p class="mb-0">You suggested answers on {{ $suggestions }} {{ Str::plural('question', $suggestions) }}. Only official entries affect scores.</p>
                @endif
            </section>
        </div>
        <div class="col-lg-5">
            <section class="module-card p-3 p-md-4 h-100">
                <h2>Streaks</h2>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr><th scope="col">Result</th><th scope="col">Current</th><th scope="col">Best</th></tr></thead>
                        <tbody>
                            <tr><th scope="row">Correct</th><td>{{ $correct_streak }}</td><td>{{ $best_correct_streak }}</td></tr>
                            @unless ($selected)
                                <tr><th scope="row">Event wins</th><td>{{ $win_streak }}</td><td>{{ $best_win_streak }}</td></tr>
                            @endunless
                        </tbody>
                    </table>
                </div>
                <p class="text-secondary mt-2 mb-0">Correct streaks count consecutive correct verdicts. Skipped and unanswered questions leave the streak intact.</p>
            </section>
        </div>
    </div>
    <section class="module-card p-3 p-md-4 mb-4">
        <h2>Response times</h2>
        <p>{{ $times['buzz']['count'] ?? 0 }} {{ Str::plural('buzz', $times['buzz']['count'] ?? 0) }} · First in the queue {{ $first_buzzes }} {{ Str::plural('time', $first_buzzes) }}</p>
        @include('statistics.times')
    </section>
    @include('statistics.breakdown', ['title' => 'Categories', 'rows' => $categories, 'hint' => 'Highest accuracy first. Compare the number of judged answers before choosing a topic to practise.'])
    @include('statistics.breakdown', ['title' => 'Difficulty', 'rows' => $difficulty, 'hint' => 'Each question keeps the difficulty it had at the start of the game.'])
    @unless ($selected)
        <section class="module-card p-3 p-md-4" id="history">
            <h2>Event history</h2>
            <p class="text-secondary">Open a completed event to see its breakdown. Team events show your team’s final place and score.</p>
            <div class="list-group list-group-flush mb-3">
                @forelse ($history as $game)
                    <a class="list-group-item list-group-item-action d-flex flex-wrap align-items-center justify-content-between gap-2 py-3"
                        href="{{ route('statistics.index', ['scope' => $scope, 'event' => $game['id']]) }}">
                        <div class="text-break">
                            <strong>{{ $game['name'] }}</strong>
                            @if ($game['place'] === 1)<span class="badge text-bg-success">Won</span>@endif
                            <div class="small text-secondary">{{ $game['team'] ?? 'Individual' }} · {{ \App\Support\ViewerTime::format($game['completed_at'], $timezone) }}</div>
                        </div>
                        <div>
                            <strong>Place {{ $game['place'] }} · {{ $game['score'] }} points</strong>
                            <div class="small text-secondary">{{ $game['totals']->correct }} correct · {{ $game['totals']->wrong }} wrong · {{ $game['totals']->seen }} seen</div>
                        </div>
                    </a>
                @empty
                    <p>No more events. <a href="{{ route('statistics.index', ['scope' => $scope]) }}">Back to the first page</a></p>
                @endforelse
            </div>
            {{ $history->links() }}
        </section>
    @endunless
@endif
@endsection
