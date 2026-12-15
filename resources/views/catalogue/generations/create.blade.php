@extends('layouts.account')
@section('title', $scheduled ? 'Schedule question generation' : 'Generate questions')
@section('content')
<a href="{{ $scheduled ? route('catalogue.generation-schedules.index') : route('catalogue.generations.index') }}">Back to {{ $scheduled ? 'generation schedules' : 'generation requests' }}</a>
<h1 class="h2 my-4">{{ $scheduled ? 'Schedule question generation' : 'Generate questions' }}</h1>
@include('catalogue.generations.navigation')
<p>Describe the questions you want. Generated questions are saved in your private imports and wait for AI validation and human acceptance before entering the usable catalogue.</p>
<p class="alert alert-info">Generation uses the installation's paid AI provider account. Each call has an output-token budget, and provider limits apply to calls made in the past 24 hours. Graphics requests produce suggestions for later review.</p>
@php
    $availableProviders = array_filter($providers, fn (array $provider) => $provider['enabled'] && $provider['configured']);
    $defaultProviderId = array_key_first($availableProviders) ?? array_key_first($providers);
    $selectedProvider = old('provider_id', $defaultProviderId);
    $selectedProvider = is_string($selectedProvider) ? $selectedProvider : $defaultProviderId;
    $chosenProvider = $providers[$selectedProvider] ?? ($providers[$defaultProviderId] ?? null);
    $field = function (string $name, mixed $default = ''): string {
        $value = old($name, $default);
        return is_scalar($value) ? (string) $value : '';
    };
    $selectedTypes = old('answer_types', ['multiple_choice']);
    $selectedTypes = is_array($selectedTypes) ? $selectedTypes : [];
@endphp
@if ($availableProviders === [])
    <div class="alert alert-warning">
        <p class="mb-0">No AI provider is ready for generation. A system owner must configure a model and credential and enable the provider.</p>
        @can('access-system')
            <a class="d-inline-block mt-2" href="{{ route('catalogue.ai-providers.index') }}">Configure AI providers</a>
        @endcan
    </div>
@endif
<form method="POST" action="{{ $scheduled ? route('catalogue.generation-schedules.store') : route('catalogue.generations.store') }}">
    @csrf
    <input type="hidden" name="submission_key" value="{{ $field('submission_key', $submissionKey) }}">
    @if ($scheduled)
        <section class="module-card mb-4">
            <h2 class="h4">Schedule</h2>
            <div class="row g-3">
                <div class="col-md-8">
                    <label class="form-label" for="schedule-name">Schedule name</label>
                    <input id="schedule-name" name="name" class="form-control" maxlength="100" value="{{ $field('name') }}" required placeholder="For example: weekly Canadian geography">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="interval-hours">Repeat every (hours)</label>
                    <input id="interval-hours" name="interval_hours" type="number" class="form-control" min="1" max="168" value="{{ $field('interval_hours', 24) }}" required aria-describedby="schedule-interval-help">
                </div>
            </div>
            <p id="schedule-interval-help" class="form-text">Use 24 for daily intervals or 168 for weekly intervals. These are elapsed hours; the next due time is shown after saving.</p>
            <input type="hidden" name="active" value="0">
            <div class="form-check">
                <input id="schedule-active" name="active" type="checkbox" class="form-check-input" value="1" @checked($field('active', 0) === '1')>
                <label for="schedule-active" class="form-check-label">Enable recurring generation using the provider account</label>
            </div>
            <p class="form-text mb-0">Leave disabled to save the schedule for later. You can pause it at any time. Changing the topic or generation brief requires a new schedule.</p>
        </section>
    @endif
    <section class="module-card mb-4">
        <h2 class="h4">Generation brief</h2>
        <div class="row g-3">
            <div class="col-md-6">
                <label for="generation-provider" class="form-label">AI provider</label>
                <select id="generation-provider" name="provider_id" class="form-select" required>
                    @if ($providers === [])
                        <option value="">No installed generation providers</option>
                    @endif
                    @foreach ($providers as $provider)
                        <option value="{{ $provider['id'] }}" @selected($selectedProvider === $provider['id']) @disabled(! $provider['enabled'] || ! $provider['configured'])>{{ $provider['name'] }}{{ ! $provider['enabled'] ? ' — disabled' : (! $provider['configured'] ? ' — not configured' : '') }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label for="generation-amount" class="form-label">Number of questions</label>
                <input id="generation-amount" name="amount" type="number" class="form-control" min="1" max="10" value="{{ $field('amount', min(5, $chosenProvider['max_batch_size'] ?? 5)) }}" required>
            </div>
            <div class="col-md-3">
                <label for="generation-budget" class="form-label">Maximum output tokens</label>
                <input id="generation-budget" name="max_output_tokens" type="number" class="form-control" min="512" max="16000" value="{{ $field('max_output_tokens', $chosenProvider['max_output_tokens'] ?? 8000) }}" required aria-describedby="generation-budget-help">
            </div>
            <div class="col-12">
                <p id="generation-budget-help" class="form-text mb-0">This is the output budget for each provider call, including any model reasoning. Recorded usage appears on the request when the provider supplies it. Token limits are not a dollar price.</p>
            </div>
            @foreach ($providers as $provider)
                <div class="col-12">
                    <p class="small text-secondary mb-0"><strong>{{ $provider['name'] }}</strong>: up to {{ $provider['max_batch_size'] }} questions and {{ number_format($provider['max_output_tokens']) }} output tokens per call; up to {{ $provider['author_daily_request_limit'] }} calls per author and {{ $provider['daily_request_limit'] }} calls across this installation in the past 24 hours.</p>
                </div>
            @endforeach
            <div class="col-12">
                <label for="generation-topic" class="form-label">Subject and instructions</label>
                <textarea id="generation-topic" name="topic" class="form-control" rows="4" maxlength="1000" required placeholder="For example: Canadian geography questions for a family trivia night">{{ $field('topic') }}</textarea>
            </div>
            <div class="col-12">
                <fieldset>
                    <legend class="h6">Question types</legend>
                    <div class="d-flex flex-wrap gap-3">
                        @foreach (['multiple_choice' => 'Multiple choice', 'text' => 'Exact word or text', 'number' => 'Exact number', 'date' => 'Exact date'] as $type => $label)
                            <div class="form-check">
                                <input id="generation-type-{{ $type }}" name="answer_types[]" type="checkbox" class="form-check-input" value="{{ $type }}" @checked(in_array($type, $selectedTypes, true))>
                                <label for="generation-type-{{ $type }}" class="form-check-label">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                    <p class="form-text mb-0">Choose at least one type. The provider can use any selected type across the batch.</p>
                </fieldset>
            </div>
        </div>
    </section>
    <section class="module-card mb-4">
        <h2 class="h4">Classification and audience</h2>
        <div class="row g-3">
            @foreach (['category' => 'Category', 'subcategory' => 'Subcategory'] as $name => $label)
                <div class="col-md-6">
                    <label for="generation-{{ $name }}" class="form-label">{{ $label }}</label>
                    <input id="generation-{{ $name }}" name="{{ $name }}" class="form-control" maxlength="120" value="{{ $field($name) }}">
                </div>
            @endforeach
            <div class="col-md-6">
                <label for="generation-language" class="form-label">Original language</label>
                <input id="generation-language" name="language" class="form-control" maxlength="35" value="{{ $field('language') }}" placeholder="en, fr, es or en-CA" aria-describedby="generation-language-help">
                <p id="generation-language-help" class="form-text mb-0">Optional language for the generated text. Translation management remains a separate feature.</p>
            </div>
            <div class="col-md-6">
                <label for="generation-difficulty" class="form-label">Requested difficulty</label>
                <select id="generation-difficulty" name="difficulty" class="form-select">
                    <option value="">No estimate specified</option>
                    @foreach (['easy', 'medium', 'hard'] as $level)
                        <option value="{{ $level }}" @selected($field('difficulty') === $level)>{{ ucfirst($level) }}</option>
                    @endforeach
                </select>
                <p class="form-text mb-0">A generation target. Gameplay statistics will provide measured performance later.</p>
            </div>
            @include('questions.classification-fields')
            <div class="col-12">
                <label for="generation-geography" class="form-label">Geographical relevance</label>
                <input id="generation-geography" name="geographic_relevance" class="form-control" maxlength="255" value="{{ $field('geographic_relevance') }}" placeholder="Ontario, Canada">
            </div>
        </div>
    </section>
    <section class="module-card mb-4">
        <h2 class="h4">Source material and graphics</h2>
        <label for="generation-reference" class="form-label">Reference text (optional)</label>
        <textarea id="generation-reference" name="reference_text" class="form-control" rows="6" maxlength="12000" aria-describedby="generation-reference-help">{{ $field('reference_text') }}</textarea>
        <p id="generation-reference-help" class="form-text">Paste the material the provider should use. This text is sent to the selected provider with your brief. Links are treated as text; this request does not retrieve web pages. Factual references suggested by the model still need review.</p>
        <label for="generation-graphics" class="form-label">Graphics</label>
        <select id="generation-graphics" name="graphics" class="form-select">
            <option value="none" @selected($field('graphics', 'none') === 'none')>No graphics suggestions</option>
            <option value="suggest" @selected($field('graphics', 'none') === 'suggest')>Suggest useful graphics for review</option>
        </select>
        <p class="form-text mb-0">Suggestions describe possible illustrations. Image generation and approval belong to the later enrichment workflow.</p>
    </section>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary" @disabled($availableProviders === [])>{{ $scheduled ? 'Save generation schedule' : 'Queue generation' }}</button>
        <a class="btn btn-outline-secondary" href="{{ $scheduled ? route('catalogue.generation-schedules.index') : route('catalogue.generations.index') }}">Cancel</a>
    </div>
</form>
@endsection
