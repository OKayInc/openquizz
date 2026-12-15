@extends('layouts.account')
@section('title', $version ? 'Revise catalogue question' : 'Create catalogue question')
@section('content')
<a href="{{ $version ? route('catalogue.show', $version) : route('catalogue.index') }}">{{ $version ? 'Back to question preview' : 'Back to catalogue' }}</a>
<h1 class="h2 mt-4">{{ $version ? 'Revise catalogue question' : 'Create catalogue question' }}</h1>
<p class="text-secondary">Save questions directly in your catalogue, then reuse them in events or submit them for global review.</p>
@if ($version)
    <p class="alert alert-info">Editing version {{ $version->revision }} creates a new private revision. Earlier versions, event copies and their statistics remain available.</p>
@endif
@if ($errors->any())
    <p class="alert alert-warning">Your text and existing image choices have been kept. Reselect any new image files before saving.</p>
@endif
@php
    $snapshot = $version?->snapshot ?? [];
    $field = function (string $name, mixed $default = null) use ($version): string {
        $value = old($name, $default ?? $version?->getAttribute($name));
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (is_scalar($value) ? (string) $value : '');
    };
    $type = $field('answer_type', $version?->answer_type ?? 'multiple_choice');
    $options = collect($snapshot['options'] ?? [])->values();
    $correct = $options->search(fn ($option) => $option['is_correct']);
    $storedPrompt = $version?->media->where('kind', 'prompt')->keyBy('id') ?? collect();
    $promptOrder = old('prompt_image_ids', $storedPrompt->keys()->all());
    $promptImages = collect(is_array($promptOrder) ? $promptOrder : [])->map(fn ($id) => is_string($id) ? $storedPrompt->get($id) : null)->filter();
    $optionImages = $version?->media->where('kind', 'option')->keyBy('position') ?? collect();
    $allOptionImages = $version?->media->where('kind', 'option')->keyBy('id') ?? collect();
@endphp
<form method="POST" enctype="multipart/form-data" action="{{ $version ? route('catalogue.questions.update', $version) : route('catalogue.questions.store') }}" data-question-editor data-catalogue-editor>
    @csrf
    @if ($version)
        @method('PUT')
        <input type="hidden" name="fingerprint" value="{{ $field('fingerprint', $fingerprint) }}">
    @endif
    <input type="hidden" name="submission_key" value="{{ $field('submission_key', $submissionKey) }}">
    <section class="module-card mb-4">
        <h2 class="h4">Question and format</h2>
        <label for="prompt" class="form-label">Question text</label>
        <textarea id="prompt" name="prompt" class="form-control mb-3" rows="4" maxlength="10000" required>{{ $field('prompt') }}</textarea>
        <label for="answer-type" class="form-label">Answer format</label>
        <select id="answer-type" name="answer_type" class="form-select" data-answer-type>
            @foreach (['multiple_choice' => 'Multiple choice', 'text' => 'Exact word or text', 'number' => 'Exact number', 'date' => 'Exact date'] as $key => $label)
                <option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </section>

    <fieldset class="module-card mb-4" data-answer-section="multiple_choice">
        <legend class="h4">Multiple-choice answers</legend>
        <p>Provide two to eight distinct options using text, images or both. Select one correct answer. Leave unused options empty.</p>
        <input type="hidden" name="option_media_ids" value="">
        <input type="hidden" name="option_media_present" value="1">
        <div data-option-list>
            @for ($i = 0; $i < 8; $i++)
                @php
                    $option = $options->get($i);
                    $imageId = $field('option_media_ids.'.$i, $optionImages->get($option['position'] ?? 0)?->id);
                    $image = $allOptionImages->get($imageId);
                @endphp
                <div class="border rounded p-3 mb-3" data-option-row>
                    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
                        <span class="fw-semibold" data-option-caption>Option {{ chr(65 + $i) }}</span>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-option-move="up" hidden>Move earlier</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-option-move="down" hidden>Move later</button>
                        </div>
                    </div>
                    <label class="form-label" for="option-{{ $i }}" data-label-for="text">Answer text</label>
                    <input id="option-{{ $i }}" name="options[]" class="form-control" maxlength="1000" value="{{ $field('options.'.$i, $option['label'] ?? '') }}" data-option-text>
                    <div class="form-check mt-2">
                        <input id="correct-{{ $i }}" type="radio" class="form-check-input" name="correct_option" value="{{ $i }}" @checked($field('correct_option', $correct === false ? '' : $correct) === (string) $i) data-option-correct>
                        <label class="form-check-label" for="correct-{{ $i }}" data-label-for="correct">Correct answer</label>
                    </div>
                    <input type="hidden" name="option_media_ids[{{ $i }}]" value="{{ $imageId }}" data-option-media>
                    @if ($image)
                        <img src="{{ route('catalogue.media', [$version, $image]) }}" class="img-fluid rounded my-2 object-fit-contain" style="max-height: 160px" alt="Image for option {{ chr(65 + $i) }}" data-option-image-preview>
                        <div class="form-check mb-2">
                            <input id="remove-option-{{ $i }}" type="checkbox" class="form-check-input" name="remove_option_images[{{ $i }}]" value="1" @checked($field('remove_option_images.'.$i) === '1') data-option-remove-image>
                            <label class="form-check-label" for="remove-option-{{ $i }}" data-label-for="remove">Remove existing image</label>
                        </div>
                    @endif
                    <label for="option-image-{{ $i }}" class="form-label small mt-2" data-label-for="upload">{{ $image ? 'Replace image (optional)' : 'Add image (optional)' }}</label>
                    <input id="option-image-{{ $i }}" name="option_images[{{ $i }}]" type="file" class="form-control" accept="image/jpeg,image/png,image/webp" data-option-upload>
                </div>
            @endfor
        </div>
        <button type="button" class="btn btn-outline-secondary mb-3" data-add-option hidden>Add answer option</button>
        <p class="form-text mb-0">To remove an option, clear its text and remove its image. Moving an option keeps its correct-answer selection and image together.</p>
    </fieldset>

    <fieldset class="module-card mb-4" data-answer-section="exact">
        <legend class="h4">Exact answer</legend>
        <label for="exact-answer" class="form-label">Correct answer</label>
        <input id="exact-answer" name="exact_answer" class="form-control" maxlength="2000" value="{{ $field('exact_answer', $snapshot['exact_answer'] ?? '') }}">
        <div class="form-text">For numbers, use an exact decimal without units or grouping. For dates, use a full date in YYYY-MM-DD format.</div>
        <fieldset class="mt-3" data-alternatives>
            <label for="alternatives" class="form-label">Alternative correct text answers</label>
            @php($alternatives = old('alternative_answers', $snapshot['alternative_answers'] ?? []))
            <textarea id="alternatives" name="alternative_answers" class="form-control" rows="3" maxlength="200000" aria-describedby="alternatives-help">{{ is_array($alternatives) ? implode("\n", array_filter($alternatives, 'is_string')) : (is_string($alternatives) ? $alternatives : '') }}</textarea>
            <div id="alternatives-help" class="form-text">Enter one per line, up to 100. Matching ignores case, accents, punctuation and repeated spaces.</div>
        </fieldset>
    </fieldset>

    <section class="module-card mb-4">
        <h2 class="h4">Question images</h2>
        <p class="form-text">Keep up to eight images in display order. JPEG, PNG or WebP, up to 2 MiB and 4096 × 4096 pixels per file. The same limits apply to answer images.</p>
        <input type="hidden" name="prompt_image_ids" value="">
        <input type="hidden" name="prompt_images_present" value="1">
        <div class="row g-3 mb-3" data-prompt-image-list>
            @foreach ($promptImages as $image)
                <div class="col-sm-6 col-lg-4" data-prompt-image>
                    <div class="border rounded p-3 h-100">
                        <img src="{{ route('catalogue.media', [$version, $image]) }}" class="img-fluid w-100 object-fit-contain" style="height: 160px" alt="Question image {{ $loop->iteration }}">
                        <div class="form-check mt-2">
                            <input type="checkbox" class="form-check-input" id="keep-{{ $image->id }}" name="prompt_image_ids[]" value="{{ $image->id }}" checked>
                            <label class="form-check-label" for="keep-{{ $image->id }}">Keep image <span data-image-number>{{ $loop->iteration }}</span></label>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-image-move="up" hidden>Move earlier</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-image-move="down" hidden>Move later</button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        <label for="question-images" class="form-label">Add images</label>
        <input id="question-images" name="question_images[]" type="file" multiple class="form-control" accept="image/jpeg,image/png,image/webp">
        <div class="form-text">New images follow the retained images in upload order. Uncheck an existing image to remove it from the new revision.</div>
    </section>

    @include('catalogue.metadata-fields')

    <section class="module-card mb-4">
        <h2 class="h4">Suggested gameplay settings</h2>
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label" for="question-mode">Answer mode</label>
                <select id="question-mode" name="answer_mode" class="form-select" data-default-mode="buzzer">
                    <option value="" @selected($field('answer_mode', $snapshot['answer_mode'] ?? '') === '')>Use event default</option>
                    <option value="direct" @selected($field('answer_mode', $snapshot['answer_mode'] ?? '') === 'direct')>Direct answer</option>
                    <option value="buzzer" @selected($field('answer_mode', $snapshot['answer_mode'] ?? '') === 'buzzer')>Buzzer</option>
                </select>
            </div>
            <div class="col-md-4" data-buzzer-delivery>
                <label class="form-label" for="buzzer-delivery">After buzzing</label>
                <select id="buzzer-delivery" name="buzzer_delivery" class="form-select">
                    <option value="verbal" @selected($field('buzzer_delivery', $snapshot['buzzer_delivery'] ?? 'verbal') === 'verbal')>Answer aloud</option>
                    <option value="phone" @selected($field('buzzer_delivery', $snapshot['buzzer_delivery'] ?? '') === 'phone')>Submit by phone, then speak</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="seconds">Answering time in seconds</label>
                <input id="seconds" name="time_limit_seconds" type="number" class="form-control" min="1" max="3600" value="{{ $field('time_limit_seconds', $snapshot['time_limit_seconds'] ?? '') }}">
                <div class="form-text">Leave blank to inherit the event timer. Hosts can adjust this after importing.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="recommended-reward">Suggested reward points</label>
                <input id="recommended-reward" name="recommended_correct_points" class="form-control" type="number" min="1" max="1000000" value="{{ $field('recommended_correct_points') }}">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="recommended-penalty">Suggested incorrect-answer penalty</label>
                <input id="recommended-penalty" name="recommended_incorrect_penalty" class="form-control" type="number" min="2" max="1000000" value="{{ $field('recommended_incorrect_penalty') }}">
                <div class="form-text">Enter a positive amount larger than the reward. Fill both suggestions or leave both blank.</div>
            </div>
        </div>
        <div class="form-check mt-3">
            <input type="hidden" name="is_tiebreaker" value="0">
            <input id="reserve" name="is_tiebreaker" type="checkbox" class="form-check-input" value="1" @checked($field('is_tiebreaker', $snapshot['is_tiebreaker'] ?? false) === '1')>
            <label class="form-check-label" for="reserve">Reserve for a first-place tie-breaker</label>
        </div>
        <p class="form-text mb-0 mt-3">Points and penalties are advisory. Imported questions use the event’s scoring rules.</p>
    </section>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">{{ $version ? 'Save revision and preview' : 'Save privately and preview' }}</button>
        <a href="{{ $version ? route('catalogue.show', $version) : route('catalogue.index') }}" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
@endsection
