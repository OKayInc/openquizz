@extends('layouts.account')
@section('title', 'Catalogue preview')
@section('content')
<div class="d-flex gap-3 flex-wrap">
    <a href="{{ route('catalogue.index', ['scope' => $mine ? 'mine' : ($version->status === 'pending' ? 'review' : 'global')] + $selectionParameters) }}">Back to catalogue</a>
    @if ($destinationEvent)
        <a href="{{ route('events.questions.index', $destinationEvent) }}">Back to question bank</a>
    @endif
</div>
<h1 class="h2 mt-4">Catalogue preview</h1>
<p class="text-secondary text-break">{{ $version->category ?? 'Uncategorized' }}{{ $version->subcategory ? ' / '.$version->subcategory : '' }} · Version {{ $version->revision }} · {{ ucfirst($version->status) }} · {{ ucfirst($version->access) }} · Original language: {{ $version->language ?? 'unspecified' }}</p>
@if ($destinationEvent)
    <p class="alert alert-info text-break">Selecting a question for <strong>{{ $destinationEvent->name }}</strong>. Including it creates an independent event copy linked to this catalogue version.</p>
@endif
@unless ($destinationEvent)
<div class="d-flex flex-wrap gap-2 mb-4">
    @if ($editable)
        <a href="{{ route('catalogue.questions.edit', $version) }}" class="btn btn-primary">{{ $version->status === 'retired' ? 'Restore as a new revision' : 'Edit as a new revision' }}</a>
        @if ($version->status !== 'retired' && ! \App\Domain\Questions\QuestionCatalogue::playing(request()->user()))
            <a href="{{ route('catalogue.reviews.create', ['target_type' => 'catalogue_version', 'target_id' => $version->id]) }}" class="btn btn-outline-primary">Request AI review</a>
        @endif
    @elseif ($mine && $latest && $latest->id !== $version->id && $latest->status !== 'pending')
        <a href="{{ route('catalogue.questions.edit', $latest) }}" class="btn btn-outline-primary">Edit latest version</a>
    @endif
    @if ($duplicable)
        <form method="POST" action="{{ route('catalogue.questions.duplicate', $version) }}">
            @csrf
            <input type="hidden" name="submission_key" value="{{ (string) Str::uuid7() }}">
            <button class="btn btn-outline-secondary">Duplicate privately</button>
        </form>
    @endif
    @if ($mine && $latest?->id === $version->id && $version->status !== 'retired')
        <form method="POST" action="{{ route('catalogue.questions.retire', $version) }}" data-confirm="Retire this question and remove its published versions from the global catalogue? Existing event copies and history will be preserved.">
            @csrf
            <button class="btn btn-outline-danger">Retire question</button>
        </form>
    @endif
</div>
@endunless
@if ($mine && $version->status === 'pending')
    <p class="alert alert-info">This version is awaiting global review.@unless ($destinationEvent) Withdraw the submission to create a revision now, or wait for the review result.@endunless</p>
@elseif ($mine && $version->status === 'retired')
    <p class="alert alert-secondary">This version is retired. Existing events and its historical statistics are preserved.</p>
@endif
@if ($history->count() > 1)
    <nav class="d-flex gap-3 flex-wrap mb-3" aria-label="Version history">
        @foreach ($history as $entry)
            <a href="{{ route('catalogue.show', ['version' => $entry] + $selectionParameters) }}" @if ($entry->id === $version->id) aria-current="page" @endif>v{{ $entry->revision }} · {{ $entry->status }}</a>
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
        <p class="mb-0">{{ $snapshot['is_tiebreaker'] ? 'Tie-breaker' : 'Regular question' }} · {{ ucfirst($snapshot['answer_mode'] ?? 'event mode') }} · {{ $snapshot['time_limit_seconds'] ? $snapshot['time_limit_seconds'].' seconds' : 'Event time limit' }}</p>
    @endif
</section>
@unless ($locked)
    <section class="module-card mb-4">
        <h2 class="h5">Question details</h2>
        <dl class="row mb-0">
            <dt class="col-sm-4">Author difficulty</dt>
            <dd class="col-sm-8">{{ ucfirst($version->difficulty ?? 'unrated') }}</dd>
            @php($classification = \App\Domain\Questions\QuestionClassification::values($version))
            @php($educationChoices = \App\Domain\Questions\QuestionClassificationOptions::educationLevels())
            @php($countryChoices = \App\Domain\Questions\QuestionClassificationOptions::countries())
            @if ($classification['audience_tags'])
                <dt class="col-sm-4">Intended audience</dt>
                <dd class="col-sm-8 d-flex flex-wrap gap-1">
                    @foreach ($classification['audience_tags'] as $tag)
                        <span class="badge text-bg-secondary text-wrap text-break">{{ $tag }}</span>
                    @endforeach
                </dd>
            @endif
            @if ($classification['education_level'] !== null)
                <dt class="col-sm-4">Maximum education level</dt>
                <dd class="col-sm-8 text-break">{{ $educationChoices[$classification['education_level']] ?? $classification['education_level'] }}</dd>
            @endif
            @if ($classification['country'] !== null)
                <dt class="col-sm-4">Country</dt>
                <dd class="col-sm-8 text-break">{{ $countryChoices[$classification['country']] ?? $classification['country'] }}</dd>
            @endif
            @foreach (['geographic_relevance' => 'Geographical relevance', 'source' => 'Source', 'licence' => 'Licence', 'copyright' => 'Copyright and image attribution'] as $field => $label)
                @if ($version->$field || in_array($field, ['source', 'licence'], true))
                    <dt class="col-sm-4">{{ $label }}</dt>
                    <dd class="col-sm-8 text-break" style="white-space: pre-wrap">{{ $version->$field ?? 'Unspecified' }}</dd>
                @endif
            @endforeach
            @if ($version->supporting_references)
                <dt class="col-sm-4">Supporting references</dt>
                <dd class="col-sm-8 text-break" style="white-space: pre-wrap">{{ $version->supporting_references }}</dd>
            @endif
            @if ($version->recommended_correct_points !== null)
                <dt class="col-sm-4">Suggested scoring</dt>
                <dd class="col-sm-8">+{{ $version->recommended_correct_points }} / −{{ $version->recommended_incorrect_penalty }} <span class="text-secondary">(event scoring applies when imported)</span></dd>
            @endif
            @foreach (['valid_from' => 'Valid from', 'valid_until' => 'Valid until', 'review_on' => 'Review on'] as $field => $label)
                @if ($version->$field)
                    <dt class="col-sm-4">{{ $label }}</dt>
                    <dd class="col-sm-8">{{ $version->$field->format('Y-m-d') }}</dd>
                @endif
            @endforeach
        </dl>
        @if ($version->review_on && $version->review_on->format('Y-m-d') <= now(\App\Support\ViewerTime::zone(request()))->toDateString())
            <p class="alert alert-warning mb-0 mt-3">The recommended review date has arrived. Check that the question and references are still accurate.</p>
        @endif
        @if ($version->import_provenance)
            <details class="mt-3">
                <summary>Original source and changes</summary>
                <dl class="row mt-3 mb-0">
                    @foreach (['provider' => 'Import provider', 'source' => 'Original source', 'source_url' => 'Source address', 'licence' => 'Original licence', 'licence_url' => 'Licence address', 'source_difficulty' => 'Source difficulty estimate'] as $key => $label)
                        @if (isset($version->import_provenance[$key]) && is_scalar($version->import_provenance[$key]))
                            <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8 text-break">{{ $version->import_provenance[$key] }}</dd>
                        @endif
                    @endforeach
                </dl>
                @if (is_array($version->import_provenance['transformations'] ?? null))
                    <ul class="small mb-0">
                        @foreach ($version->import_provenance['transformations'] as $change)
                            @if (is_scalar($change))
                                <li class="text-break">{{ $change }}</li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            </details>
        @endif
    </section>
@endunless
@if ($importable)
    <section class="module-card mb-4">
        <h2 class="h5">{{ $destinationEvent ? 'Include in this event' : 'Add to an event' }}</h2>
        @if (! $destinationEvent && $targets->isEmpty())
            <p class="mb-0">Create a draft event to add a copy of this question.</p>
        @else
            <form method="POST" action="{{ route('catalogue.import', $version) }}" class="d-flex align-items-end gap-2 flex-wrap">
                @csrf
                @if ($destinationEvent)
                    <input type="hidden" name="destination_event_id" value="{{ $destinationEvent->id }}">
                    <input type="hidden" name="return_to_event" value="1">
                    <p class="mb-2 flex-grow-1 text-break">Draft event <strong>{{ $destinationEvent->name }}</strong></p>
                @else
                    <div class="flex-grow-1">
                        <label for="destination" class="form-label">Draft event</label>
                        <select id="destination" name="destination_event_id" class="form-select" required>
                            <option value="">Choose an event</option>
                            @foreach ($targets as $target)
                                <option value="{{ $target->id }}" @selected(old('destination_event_id') === $target->id)>{{ $target->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button class="btn btn-primary">{{ $destinationEvent ? 'Include question' : 'Add and edit copy' }}</button>
            </form>
            <p class="form-text mb-0">Event scoring applies. Changes to the copy leave the catalogue intact.</p>
        @endif
    </section>
@elseif ($destinationEvent)
    <p class="alert alert-secondary">This question cannot be included in an event. Choose an active free question from your catalogue or a published free question from the global catalogue.</p>
@endif
@if (! $destinationEvent && ($mine || $admin))
    <form method="POST" class="d-flex gap-2 flex-wrap mb-4" action="{{ route('catalogue.moderate', $version) }}">
        @csrf
        @method('PATCH')
        @if ($mine && $version->status === 'private' && $history->first()->id === $version->id)
            @if ($version->source && $version->licence)
                <button class="btn btn-outline-primary" name="action" value="submit">Submit for global review</button>
            @else
                <p>To submit for global review, <a href="{{ route('catalogue.questions.edit', $version) }}">save a revision</a> with a source and licence covering the question and images.</p>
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
