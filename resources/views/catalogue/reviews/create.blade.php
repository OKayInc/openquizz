@extends('layouts.account')
@section('title', 'Request AI review')
@section('content')
<a href="{{ route('catalogue.reviews.index') }}">Back to AI reviews</a>
<h1 class="h2 my-4">Request AI review</h1>
@include('catalogue.generations.navigation')
@if ($target === null)
    <section class="module-card">
        <h2 class="h4">Choose a question to review</h2>
        <p>Open a question you own, then choose <strong>Request AI review</strong>. Imported drafts can be reviewed before they enter the catalogue.</p>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('catalogue.index') }}" class="btn btn-primary">Choose from my catalogue</a>
            <a href="{{ route('catalogue.imports.index') }}" class="btn btn-outline-primary">Choose an imported draft</a>
        </div>
    </section>
@else
    <section class="module-card mb-4">
        <p class="small text-secondary">{{ $target['type'] === 'catalogue_version' ? 'Your catalogue question' : 'Your imported draft' }}</p>
        <h2 class="h4 text-break">{{ $target['prompt'] }}</h2>
        <a href="{{ $target['url'] }}">Open original question</a>
    </section>
    <p>Choose what to review and add any factual material that should inform the result. Saving this request does not call the AI provider. You will start processing separately.</p>
    <form method="POST" action="{{ route('catalogue.reviews.store') }}">
        @csrf
        <input type="hidden" name="target_type" value="{{ $target['type'] }}">
        <input type="hidden" name="target_id" value="{{ $target['id'] }}">
        <input type="hidden" name="submission_key" value="{{ is_string(old('submission_key')) ? old('submission_key') : $submissionKey }}">
        <section class="module-card mb-4">
            <label for="review-provider" class="form-label">Review provider</label>
            <select id="review-provider" name="provider_id" class="form-select mb-3" required>
                @foreach ($providers as $provider)
                    <option value="{{ $provider['id'] }}" @selected(old('provider_id', 'openai') === $provider['id'])>{{ $provider['name'] }}{{ $provider['enabled'] && $provider['configured'] ? '' : ' — setup needed before processing' }}</option>
                @endforeach
            </select>
            <fieldset>
                <legend class="h5">Review areas</legend>
                @php($selectedChecks = old('checks', array_keys($checkLabels)))
                @foreach ($checkLabels as $check => $label)
                    <div class="form-check mb-2">
                        <input id="check-{{ $check }}" name="checks[]" value="{{ $check }}" type="checkbox" class="form-check-input" @checked(is_array($selectedChecks) && in_array($check, $selectedChecks, true))>
                        <label for="check-{{ $check }}" class="form-check-label">{{ $label }}</label>
                    </div>
                @endforeach
                <p class="form-text mb-0">Imported OpenTDB and AI drafts need an accuracy review before acceptance. Graphic review suggests an illustration; generating an image is a separate optional action.</p>
            </fieldset>
        </section>
        <section class="module-card mb-4">
            <label for="review-reference" class="form-label">Supporting factual material (optional)</label>
            <textarea id="review-reference" name="reference_text" class="form-control" rows="7" maxlength="12000" aria-describedby="review-reference-help">{{ is_string(old('reference_text')) ? old('reference_text') : '' }}</textarea>
            <p id="review-reference-help" class="form-text mb-0">Include relevant facts, excerpts and source names. This material is sent to the review provider when you start processing. References are assessed as evidence; a supplied link alone does not establish that a claim is correct.</p>
        </section>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-primary" @disabled($providers === [])>Save review request</button>
            <a href="{{ $target['url'] }}" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
    @if ($providers === [])
        <p class="alert alert-info mt-3">No AI review provider is installed.</p>
    @endif
@endif
@endsection
