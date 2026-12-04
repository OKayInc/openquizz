@extends('layouts.account')
@section('title', 'Questions · '.$event->name)
@section('content')
<a href="{{ route('events.show', $event) }}">Back to event</a>
<h1 class="h2 my-4">Question bank · {{ $event->name }}</h1>
@php($draft = $event->state === \App\Domain\Events\EventState::Draft)
<p class="text-secondary">Questions and categories belong to this event. All its authorized hosts can collaborate.</p>
@if (! $draft)
    <div class="alert alert-info">This event is not a draft. Question editing is locked.</div>
@endif
<section class="module-card mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2 class="h4 mb-0">Questions ({{ $questions->total() }})</h2>
        @if ($draft)
            <a href="{{ route('events.questions.create', $event) }}" class="btn btn-primary">Add question</a>
        @endif
    </div>
    @forelse ($questions as $question)
        <div class="border-top py-3 mt-2">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
                <div class="flex-grow-1">
                    <p class="fw-semibold text-break mb-1">{{ $question->position }}. {{ $question->prompt }}</p>
                    <p class="small text-secondary mb-1">{{ str_replace('_', ' ', ucfirst($question->answer_type->value)) }} · {{ $question->category?->name ?? 'Uncategorized' }} · {{ $question->images_count }} question image(s)</p>
                    <p class="small mb-0">
                        +{{ $question->correct_points ?? $event->correct_points }} / −{{ $question->incorrect_penalty ?? $event->incorrect_penalty }} points ·
                        {{ $question->time_limit_seconds ?? $event->question_time_limit_seconds }} seconds
                    </p>
                </div>
                @if ($draft)
                    <div class="d-flex gap-2">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('events.questions.edit', [$event, $question]) }}">Edit</a>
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
