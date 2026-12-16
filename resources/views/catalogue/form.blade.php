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
    @include('catalogue.editor-fields')
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">{{ $version ? 'Save revision and preview' : 'Save privately and preview' }}</button>
        <a href="{{ $version ? route('catalogue.show', $version) : route('catalogue.index') }}" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
@endsection
