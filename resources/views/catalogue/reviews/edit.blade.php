@extends('layouts.account')
@section('title', 'Accept reviewed question')
@section('content')
<a href="{{ route('catalogue.reviews.show', $review->id) }}">Back to review findings</a>
<h1 class="h2 mt-4">Accept reviewed question</h1>
<p>Adjust the proposed question and answer, inspect its sources and images, then save the final version to your private catalogue.</p>
@if ($version)
    <p class="alert alert-info">Acceptance creates a new private revision. Previous versions, existing event copies and their statistics remain available.</p>
@endif
@if ($errors->any())
    <p class="alert alert-warning">Your edits and existing image choices have been kept. Reselect any new image files before saving.</p>
@endif
@if (! empty($detail['requires_resolution']))
    <p class="alert alert-warning">This review left factual questions unresolved. Check the evidence, correct the final content and explain how you resolved those issues below.</p>
@endif
@if (! empty($detail['validation_errors']))
    <div class="alert alert-warning">
        <h2 class="h5">Fields needing correction</h2>
        <ul class="mb-0">
            @foreach (\Illuminate\Support\Arr::flatten($detail['validation_errors']) as $message)
                @if (is_string($message))<li>{{ $message }}</li>@endif
            @endforeach
        </ul>
    </div>
@endif
@php
    $field = function (string $name, mixed $default = null) use ($proposal): string {
        $value = old($name, data_get($proposal, $name, $default));
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (is_scalar($value) ? (string) $value : '');
    };
    $snapshot = $proposal;
    $type = $field('answer_type', 'multiple_choice');
    $correct = is_numeric($proposal['correct_option'] ?? null) ? (int) $proposal['correct_option'] : false;
    $options = collect(is_array($proposal['options'] ?? null) ? $proposal['options'] : [])->values()->map(fn ($label, $index) => [
        'label' => is_scalar($label) ? (string) $label : '', 'position' => $index + 1, 'is_correct' => $index === $correct,
    ]);
    $storedPrompt = $version?->media->where('kind', 'prompt')->keyBy('id') ?? collect();
    $promptOrder = old('prompt_image_ids', $proposal['prompt_image_ids'] ?? $storedPrompt->keys()->all());
    $promptImages = collect(is_array($promptOrder) ? $promptOrder : [])->map(fn ($id) => is_string($id) ? $storedPrompt->get($id) : null)->filter();
    $allOptionImages = $version?->media->where('kind', 'option')->keyBy('id') ?? collect();
    $optionImages = collect();
    foreach (is_array($proposal['option_media_ids'] ?? null) ? $proposal['option_media_ids'] : [] as $position => $mediaId) {
        if (is_string($mediaId) && $allOptionImages->has($mediaId)) {
            $optionImages->put((int) $position + 1, $allOptionImages->get($mediaId));
        }
    }
@endphp
@if ($version && $version->media->where('kind', 'option')->isNotEmpty() && $optionImages->isEmpty())
    <p class="alert alert-info">The proposal changes the answer options. Original option images have not been assigned to the new answers. Add images that match the revised options if needed.</p>
@endif
<form method="POST" enctype="multipart/form-data" action="{{ route('catalogue.reviews.accept', $review->id) }}" data-question-editor data-catalogue-editor>
    @csrf
    <input type="hidden" name="source_fingerprint" value="{{ $field('source_fingerprint', $detail['source_fingerprint']) }}">
    <input type="hidden" name="submission_key" value="{{ $field('submission_key', $submissionKey) }}">
    @include('catalogue.editor-fields')
    @if ($detail['graphic']['available'] ?? false)
        <section class="module-card mb-4">
            <h2 class="h4">Generated illustration</h2>
            <img src="{{ route('catalogue.reviews.graphic', $review->id) }}" alt="Generated illustration for the reviewed question" class="img-fluid rounded mb-3" style="max-height: 24rem">
            <input type="hidden" name="include_generated_graphic" value="0">
            <div class="form-check">
                <input id="include-generated-graphic" name="include_generated_graphic" type="checkbox" class="form-check-input" value="1" @checked($field('include_generated_graphic', '0') === '1')>
                <label for="include-generated-graphic" class="form-check-label">Attach this illustration to the question</label>
            </div>
            <p class="form-text mb-0">Check its factual accuracy and any text or answer clues. It counts toward the eight-image question limit and follows your retained and uploaded images.</p>
        </section>
    @endif
    <section class="module-card mb-4">
        <h2 class="h4">Your acceptance</h2>
        <label for="resolution-notes" class="form-label">How you resolved remaining factual questions{{ ! empty($detail['requires_resolution']) ? '' : ' (optional)' }}</label>
        <textarea id="resolution-notes" name="resolution_notes" class="form-control mb-3" rows="4" maxlength="4000" @required(! empty($detail['requires_resolution']))>{{ $field('resolution_notes') }}</textarea>
        <div class="form-check">
            <input id="acknowledge-accuracy" name="acknowledge_accuracy" type="checkbox" class="form-check-input" value="1" required @checked($field('acknowledge_accuracy') === '1')>
            <label for="acknowledge-accuracy" class="form-check-label">I checked the final question, answer, sources and selected images, resolved any factual issues, and approve saving this version privately.</label>
        </div>
        <p class="form-text mb-0 mt-3">Acceptance records your decision and the AI review history. It does not publish the question globally.</p>
    </section>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">Accept and save privately</button>
        <a href="{{ route('catalogue.reviews.show', $review->id) }}" class="btn btn-outline-secondary">Return to review</a>
    </div>
</form>
@endsection
