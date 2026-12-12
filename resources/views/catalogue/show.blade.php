@extends('layouts.account')
@section('title', 'Catalogue preview')
@section('content')
<a href="{{ route('catalogue.index', ['scope' => $mine ? 'mine' : ($version->status === 'pending' ? 'review' : 'global')]) }}">Back to catalogue</a>
<h1 class="h2 mt-4">Catalogue preview</h1>
<p class="text-secondary text-break">{{ $version->category ?? 'Uncategorized' }} · Version {{ $version->revision }} · {{ ucfirst($version->status) }} · {{ ucfirst($version->access) }}</p>
@if ($history->count() > 1)
    <nav class="d-flex gap-3 flex-wrap mb-3" aria-label="Version history">
        @foreach ($history as $entry)
            <a href="{{ route('catalogue.show', $entry) }}">v{{ $entry->revision }} · {{ $entry->status }}</a>
        @endforeach
    </nav>
@endif
<section class="module-card mb-4">
    <h2 class="h4 text-break">{{ $version->prompt }}</h2>
    <p class="small text-secondary text-break">{{ str_replace('_', ' ', ucfirst($version->answer_type)) }} @if ($version->tags) · {{ $version->tags }} @endif</p>
    @if ($locked)
        <p class="alert alert-info mb-0">Paid entry. Answers, media and imports are unavailable.</p>
    @else
        @php($snapshot = $version->snapshot)
        @php($images = $version->media->where('kind', 'option')->keyBy('position'))
        <div class="d-flex flex-wrap gap-2">
            @foreach ($version->media->where('kind', 'prompt') as $image)
                <img src="{{ route('catalogue.media', [$version, $image]) }}" alt="Question image {{ $loop->iteration }}" class="img-fluid rounded mb-2" style="max-height: 16rem">
            @endforeach
        </div>
        @if ($snapshot['options'])
            <ol type="A">
                @foreach ($snapshot['options'] as $option)
                    <li class="mb-2 text-break">
                        @if ($image = $images->get($option['position']))
                            <img class="img-fluid rounded" style="max-height: 8rem" src="{{ route('catalogue.media', [$version, $image]) }}" alt="Option {{ $option['position'] }} image">
                        @endif
                        {{ $option['label'] }}
                        @if ($option['is_correct']) <span class="badge text-bg-success">Correct answer</span> @endif
                    </li>
                @endforeach
            </ol>
        @else
            <p class="text-break"><strong>Correct answer</strong> {{ $snapshot['exact_answer'] }}</p>
            @if ($snapshot['alternative_answers'])
                <p class="text-break"><strong>Also accepted</strong> {{ implode(' · ', $snapshot['alternative_answers']) }}</p>
            @endif
        @endif
        <p>{{ $snapshot['is_tiebreaker'] ? 'Tie-breaker' : 'Regular question' }} · {{ ucfirst($snapshot['answer_mode'] ?? 'event mode') }} · {{ $snapshot['time_limit_seconds'] ? $snapshot['time_limit_seconds'].' seconds' : 'Event time limit' }}</p>
        <p class="text-break mb-1"><strong>Source</strong> {{ $version->source ?? 'Unspecified' }}</p>
        <p class="text-break mb-0"><strong>Licence</strong> {{ $version->licence ?? 'Unspecified' }}</p>
    @endif
</section>
@if ($importable)
    <section class="module-card mb-4">
        <h2 class="h5">Add to an event</h2>
        @if ($targets->isEmpty())
            <p class="mb-0">Create a draft event to add a copy of this question.</p>
        @else
            <form method="POST" action="{{ route('catalogue.import', $version) }}" class="d-flex align-items-end gap-2 flex-wrap">
                @csrf
                <div class="flex-grow-1">
                    <label for="destination" class="form-label">Draft event</label>
                    <select id="destination" name="destination_event_id" class="form-select" required>
                        <option value="">Choose an event</option>
                        @foreach ($targets as $target)
                            <option value="{{ $target->id }}">{{ $target->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-primary">Add and edit copy</button>
            </form>
            <p class="form-text mb-0">Event scoring applies. Changes to the copy leave the catalogue intact.</p>
        @endif
    </section>
@endif
@if ($mine || $admin)
    <form method="POST" class="d-flex gap-2 flex-wrap mb-4" action="{{ route('catalogue.moderate', $version) }}">
        @csrf
        @method('PATCH')
        @if ($mine && $version->status === 'private' && $history->first()->id === $version->id)
            @if ($version->source && $version->licence)
                <button class="btn btn-outline-primary" name="action" value="submit">Submit for global review</button>
            @else
                <p>To submit for global review, save a revision with a source and licence from the question bank.</p>
            @endif
        @endif
        @if ($admin && $version->status === 'pending')
            <button class="btn btn-primary" name="action" value="approve">Publish globally</button>
            <button class="btn btn-outline-danger" name="action" value="reject">Reject submission</button>
        @endif
        @if ($version->status === 'published' || ($mine && $version->status === 'pending'))
            <button class="btn btn-outline-danger" name="action" value="withdraw">{{ $version->status === 'published' ? 'Unpublish' : 'Withdraw submission' }}</button>
        @endif
    </form>
@endif
@unless ($locked)
    @include('catalogue.statistics', ['statistics' => $statistics])
@endunless
@endsection
