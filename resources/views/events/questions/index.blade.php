@extends('layouts.account')
@section('title', 'Questions · '.$event->name)
@section('content')
<a href="{{ route('events.show', $event) }}">Back to event</a>
<h1 class="h2 my-4 text-break">Question bank · {{ $event->name }}</h1>
@php($draft = $event->state === \App\Domain\Events\EventState::Draft)
<p class="text-secondary">Questions and categories belong to this event. All its authorized hosts can collaborate.</p>
@if (! $draft)
    <div class="alert alert-info">This event is not a draft. Question editing and reordering are locked. You can copy questions to an authorized draft event.</div>
@endif
<section class="module-card mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2 class="h4 mb-0">Questions ({{ $questions->total() }})</h2>
        <div class="d-flex flex-wrap gap-2">
            @if ($draft)
                <a href="{{ route('catalogue.index', ['destination_event_id' => $event->id]) }}" class="btn btn-outline-primary">Include from catalogue</a>
            @else
                <a href="{{ route('catalogue.index') }}" class="btn btn-outline-primary">Question catalogue</a>
            @endif
            <a href="{{ route('events.preview', $event) }}" class="btn btn-outline-primary">Audience preview</a>
            <a href="{{ route('events.publication.review', $event) }}" class="btn btn-outline-primary">Review &amp; publish</a>
            @if ($draft)
                <a href="{{ route('events.questions.create', $event) }}" class="btn btn-primary">Add question</a>
            @endif
        </div>
    </div>
    @if ($questions->isNotEmpty() && $copyTargets->isNotEmpty())
        <form id="copy-selected-questions" method="POST" action="{{ route('events.questions.copy', $event) }}" class="border rounded p-3 mt-3">
            @csrf
            <h3 class="h6">Copy selected questions</h3>
            <p class="form-text">Select up to {{ \App\Domain\Questions\ReuseQuestions::MAX_COPY_BATCH }} questions below, choose a draft destination, then copy. Copies are independent and appended in source order.</p>
            <div class="d-flex align-items-end flex-wrap gap-2">
                <div class="flex-grow-1">
                    <label for="destination-event" class="form-label">Destination event</label>
                    <select class="form-select" name="destination_event_id" id="destination-event" required>
                        <option value="">Choose a draft event</option>
                        @foreach ($copyTargets as $target)
                            <option value="{{ $target->id }}" @selected(old('destination_event_id', $draft ? $event->id : '') === $target->id)>{{ $target->name }}{{ $target->id === $event->id ? ' (this event)' : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-outline-primary" type="submit">Copy selected</button>
            </div>
            <div class="form-text">Custom time limits are preserved. Scoring and inherited rules use the destination defaults. Matching categories are reused.</div>
        </form>
    @endif
    @forelse ($questions as $question)
        @php($ordinal = $questions->firstItem() + $loop->index)
        <div class="border-top py-3 mt-2">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
                @if ($copyTargets->isNotEmpty())
                    <div class="form-check mt-1">
                        <input type="checkbox" class="form-check-input" name="question_ids[]" value="{{ $question->id }}" form="copy-selected-questions" id="select-{{ $question->id }}" aria-label="Select question {{ $ordinal }}">
                    </div>
                @endif
                <div class="flex-grow-1">
                    <p class="fw-semibold text-break mb-1">
                        @if ($copyTargets->isNotEmpty())
                            <label for="select-{{ $question->id }}">{{ $ordinal }}. {{ $question->prompt }}</label>
                        @else
                            {{ $ordinal }}. {{ $question->prompt }}
                        @endif
                    </p>
                    <p class="small text-secondary mb-1 text-break">{{ str_replace('_', ' ', ucfirst($question->answer_type->value)) }} · {{ $question->category?->name ?? 'Uncategorized' }} · {{ $question->images_count }} question image(s)</p>
                    <p class="small mb-0">
                        @if ($question->is_tiebreaker)
                            <span class="badge text-bg-warning">Tie-breaker</span>
                        @else
                            +{{ $event->correct_points }} / −{{ $event->incorrect_penalty }} points ·
                        @endif
                        {{ ($question->answer_mode ?? $event->answer_mode->value) === 'direct' ? 'Direct answer' : 'Buzzer ('.$question->buzzer_delivery.')' }} ·
                        {{ $question->time_limit_seconds ?? $event->question_time_limit_seconds }} seconds
                    </p>
                    <a class="btn btn-sm btn-outline-secondary mt-2" href="{{ route('catalogue.create', [$event, $question]) }}">Save to my catalogue</a>
                </div>
                @if ($draft)
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('events.questions.edit', [$event, $question]) }}">Edit</a>
                        <form method="POST" action="{{ route('events.questions.copy', $event) }}">
                            @csrf
                            <input type="hidden" name="destination_event_id" value="{{ $event->id }}">
                            <input type="hidden" name="question_ids[]" value="{{ $question->id }}">
                            <button class="btn btn-outline-primary btn-sm" type="submit">Duplicate</button>
                        </form>
                        <form method="POST" action="{{ route('events.questions.move', [$event, $question]) }}" class="d-flex gap-1">
                            @csrf
                            @method('PATCH')
                            <button class="btn btn-outline-secondary btn-sm" type="submit" name="direction" value="up" @disabled($ordinal === 1)>Move earlier</button>
                            <button class="btn btn-outline-secondary btn-sm" type="submit" name="direction" value="down" @disabled($ordinal === $questions->total())>Move later</button>
                        </form>
                        <form method="POST" action="{{ route('events.questions.move', [$event, $question]) }}" class="d-flex align-items-center gap-1">
                            @csrf
                            @method('PATCH')
                            <label class="visually-hidden" for="position-{{ $question->id }}">New position for question {{ $ordinal }}</label>
                            <input type="number" class="form-control form-control-sm" id="position-{{ $question->id }}" name="position" min="1" max="{{ $questions->total() }}" value="{{ $ordinal }}" required style="width: 5rem">
                            <button class="btn btn-outline-secondary btn-sm" type="submit">Move to</button>
                        </form>
                        <form method="POST" action="{{ route('events.questions.destroy', [$event, $question]) }}" data-confirm="Delete this draft question and its answers?">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-outline-danger btn-sm">Delete</button>
                        </form>
                    </div>
                @endif
            </div>
        </div>
    @empty
        <p class="text-secondary mt-3 mb-0">No questions yet.</p>
    @endforelse
    <div class="mt-3">{{ $questions->links() }}</div>
</section>
<section class="module-card">
    <h2 class="h4">Categories</h2>
    @if ($draft)
        <form method="POST" action="{{ route('events.question-categories.store', $event) }}" class="d-flex flex-wrap align-items-end gap-2 mb-3">
            @csrf
            <div class="flex-grow-1">
                <label for="new-category" class="form-label">New category</label>
                <input id="new-category" name="name" class="form-control" maxlength="120" required placeholder="e.g. Geography">
            </div>
            <button class="btn btn-primary">Add category</button>
        </form>
    @endif
    @forelse ($categories as $category)
        <div class="border-top py-3 d-flex flex-wrap align-items-end gap-2">
            @if ($draft)
                <form class="d-flex align-items-end flex-grow-1 gap-2" method="POST" action="{{ route('events.question-categories.update', [$event, $category]) }}">
                    @csrf
                    @method('PATCH')
                    <div class="flex-grow-1">
                        <label class="form-label small" for="category-{{ $category->id }}">{{ $category->questions_count }} question(s)</label>
                        <input id="category-{{ $category->id }}" class="form-control" name="name" value="{{ $category->name }}" required maxlength="120">
                    </div>
                    <button class="btn btn-outline-primary">Rename</button>
                </form>
                <form method="POST" action="{{ route('events.question-categories.destroy', [$event, $category]) }}" data-confirm="Delete this category? Its questions will be kept.">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline-danger">Delete</button>
                </form>
            @else
                <span>{{ $category->name }} · {{ $category->questions_count }} question(s)</span>
            @endif
        </div>
    @empty
        <p class="text-secondary mb-0">No categories yet. Categories are optional.</p>
    @endforelse
</section>
@endsection
