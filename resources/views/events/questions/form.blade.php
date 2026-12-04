@extends('layouts.account')
@section('title', $question ? 'Edit question' : 'Add question')
@section('content')
<a href="{{ route('events.questions.index', $event) }}">Back to question bank</a>
<h1 class="h2 my-4">{{ $question ? 'Edit question' : 'Add question' }}</h1>
<p class="text-secondary">{{ $event->name }} · Host-only editor</p>
@php
    $type = old('answer_type', $question?->answer_type->value ?? 'multiple_choice');
    $options = $question?->options->values() ?? collect();
    $correctIndex = $options->search(fn ($option) => $option->is_correct);
@endphp
@if ($question && $question->images->isNotEmpty())
    <section class="module-card mb-4">
        <h2 class="h4">Existing question images</h2>
        <p class="form-text">Image order controls their eventual display order. Save other question edits before moving or deleting an image.</p>
        <div class="row g-3">
            @foreach ($question->images as $image)
                <div class="col-sm-6 col-lg-4">
                    <div class="border rounded p-2 h-100">
                        <img class="img-fluid rounded w-100 object-fit-contain" style="height: 160px" src="{{ route('events.questions.images.show', [$event, $question, $image]) }}" alt="Question image {{ $loop->iteration }}">
                        <div class="small mt-2">Image {{ $loop->iteration }}</div>
                        <div class="d-flex flex-wrap gap-1 mt-2">
                            @foreach (['up' => 'Move earlier', 'down' => 'Move later'] as $direction => $label)
                                <form method="POST" action="{{ route('events.questions.images.move', [$event, $question, $image]) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="direction" value="{{ $direction }}">
                                    <button class="btn btn-outline-secondary btn-sm" @disabled(($direction === 'up' && $loop->parent->first) || ($direction === 'down' && $loop->parent->last))>{{ $label }}</button>
                                </form>
                            @endforeach
                            <form method="POST" action="{{ route('events.questions.images.destroy', [$event, $question, $image]) }}" data-confirm="Remove this question image?">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-outline-danger btn-sm">Remove</button>
                            </form>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endif
<form method="POST" enctype="multipart/form-data" action="{{ $question ? route('events.questions.update', [$event, $question]) : route('events.questions.store', $event) }}" data-question-editor>
    @csrf
    @if ($question)
        @method('PATCH')
    @endif
    <section class="module-card mb-4">
        <h2 class="h4">Question</h2>
        <label for="prompt" class="form-label">Question text</label>
        <textarea id="prompt" name="prompt" class="form-control mb-3" rows="4" maxlength="10000" required>{{ old('prompt', $question?->prompt) }}</textarea>
        <label for="category" class="form-label">Category (optional)</label>
        <select id="category" name="question_category_id" class="form-select mb-3">
            <option value="">Uncategorized</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}" @selected(old('question_category_id', $question?->question_category_id) === $category->id)>{{ $category->name }}</option>
            @endforeach
        </select>
        <label for="answer-type" class="form-label">Answer format</label>
        <select id="answer-type" name="answer_type" class="form-select" data-answer-type>
            <option value="multiple_choice" @selected($type === 'multiple_choice')>Multiple choice</option>
            <option value="text" @selected($type === 'text')>Exact word or text</option>
            <option value="number" @selected($type === 'number')>Exact number</option>
            <option value="date" @selected($type === 'date')>Exact date</option>
        </select>
        @php($remaining = \App\Domain\Questions\QuestionMedia::MAX_PROMPT_IMAGES - ($question?->images->count() ?? 0))
        <div class="mt-3">
            <label for="question-images" class="form-label">Add question images</label>
            <input id="question-images" name="question_images[]" type="file" multiple class="form-control" accept="image/jpeg,image/png,image/webp" @disabled($remaining === 0)>
            <div class="form-text">{{ $remaining }} image(s) remaining. JPEG, PNG or WebP; maximum 2 MiB and 4096 × 4096 pixels per file. New images are appended in upload order.</div>
        </div>
    </section>
    <fieldset class="module-card mb-4" data-answer-section="multiple_choice">
        <legend class="h4">Multiple-choice answers</legend>
        <p>Enter two to eight distinct options. Each can contain text, an image, or both. Select exactly one correct answer. If validation fails, reselect any new image files.</p>
        @for ($i = 0; $i < 8; $i++)
            <div class="d-flex align-items-start gap-3 border-bottom py-3">
                <div class="form-check">
                    <input type="radio" class="form-check-input" name="correct_option" value="{{ $i }}" id="correct-{{ $i }}" @checked((string) old('correct_option', $correctIndex === false ? '' : $correctIndex) === (string) $i)>
                    <label class="form-check-label" for="correct-{{ $i }}">Correct</label>
                </div>
                <div class="flex-grow-1">
                    <label class="visually-hidden" for="option-{{ $i }}">Option {{ $i + 1 }}</label>
                    <input id="option-{{ $i }}" name="options[]" class="form-control" maxlength="1000" placeholder="Option {{ chr(65 + $i) }} (text optional if image present)" value="{{ old('options.'.$i, $options->get($i)?->label) }}">
                    @php($existing = $options->get($i))
                    @if ($existing)
                        <input type="hidden" name="option_ids[{{ $i }}]" value="{{ $existing->id }}">
                    @endif
                    @if ($existing?->image_path)
                        <img class="img-fluid rounded my-2 object-fit-contain" style="max-height: 160px" src="{{ route('events.questions.options.image', [$event, $question, $existing]) }}" alt="Image for option {{ chr(65 + $i) }}">
                        <div class="form-check mb-2">
                            <input type="checkbox" class="form-check-input" id="remove-option-{{ $i }}" name="remove_option_images[{{ $i }}]" value="1" @checked(old('remove_option_images.'.$i))>
                            <label class="form-check-label" for="remove-option-{{ $i }}">Remove existing image</label>
                        </div>
                    @endif
                    <label for="option-image-{{ $i }}" class="form-label small mt-2">{{ $existing?->image_path ? 'Replace image (optional)' : 'Option image (optional)' }}</label>
                    <input id="option-image-{{ $i }}" name="option_images[{{ $i }}]" type="file" class="form-control" accept="image/jpeg,image/png,image/webp">
                    <div class="form-text">A new file replaces an existing image. Clear both text and image to remove an option.</div>
                </div>
            </div>
        @endfor
    </fieldset>
    <fieldset class="module-card mb-4" data-answer-section="exact">
        <legend class="h4">Exact answer</legend>
        <label for="exact-answer" class="form-label">Correct answer</label>
        <input id="exact-answer" name="exact_answer" class="form-control" maxlength="2000" value="{{ old('exact_answer', $question?->exact_answer) }}">
        <div class="form-text">Text: enter the exact word or phrase. Number: use a plain decimal such as -12.5, without units or thousands separators. Date: use YYYY-MM-DD. Only the selected answer format is saved.</div>
    </fieldset>
    <section class="module-card mb-4">
        <h2 class="h4">Optional question-specific rules</h2>
        <p class="text-secondary">Leave blank to inherit the event defaults. To override scoring, enter both the reward and penalty.</p>
        <div class="row g-3">
            <div class="col-md-4">
                <label for="points" class="form-label">Correct answer (+)</label>
                <input id="points" name="correct_points" type="number" class="form-control" min="1" max="999999" placeholder="{{ $event->correct_points }}" value="{{ old('correct_points', $question?->correct_points) }}">
            </div>
            <div class="col-md-4">
                <label for="penalty" class="form-label">Incorrect penalty (−)</label>
                <input id="penalty" name="incorrect_penalty" type="number" class="form-control" min="2" max="1000000" placeholder="{{ $event->incorrect_penalty }}" value="{{ old('incorrect_penalty', $question?->incorrect_penalty) }}">
            </div>
            <div class="col-md-4">
                <label for="seconds" class="form-label">Time limit (seconds)</label>
                <input id="seconds" name="time_limit_seconds" type="number" class="form-control" min="1" max="3600" placeholder="{{ $event->question_time_limit_seconds }}" value="{{ old('time_limit_seconds', $question?->time_limit_seconds) }}">
            </div>
        </div>
    </section>
    <button class="btn btn-primary" type="submit">Save question</button>
    <a href="{{ route('events.questions.index', $event) }}" class="btn btn-outline-secondary">Cancel</a>
</form>
@endsection
