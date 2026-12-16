@extends('layouts.account')
@section('title', 'AI review provider settings')
@section('content')
<a href="{{ route('catalogue.reviews.index') }}">Back to AI reviews</a>
<h1 class="h2 my-4">AI review provider settings</h1>
@include('catalogue.generations.navigation')
<p>Configure the account and model used to review questions. Review processing starts only after an author explicitly requests it and uses this provider account’s paid allowance.</p>
<p>These settings are separate from question generation. Keys are encrypted and never displayed after saving. Leave the key field blank to retain the current credential.</p>
@foreach ($providers as $provider)
    @php
        $hasOldInput = old('provider_id') === $provider['id'];
        $settingValue = function (string $field) use ($provider, $hasOldInput): string {
            $value = $hasOldInput ? old($field, $provider[$field] ?? '') : ($provider[$field] ?? '');
            return is_scalar($value) ? (string) $value : '';
        };
    @endphp
    <section class="module-card mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h2 class="h4 mb-0">{{ $provider['name'] }}</h2>
            <span class="badge {{ $provider['enabled'] ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $provider['enabled'] ? 'Enabled' : 'Disabled' }}</span>
        </div>
        <p class="small text-secondary mt-2">Credential: {{ ($provider['has_key'] ?? $provider['configured']) ? 'Configured' : 'Not configured' }}</p>
        <form method="POST" action="{{ route('catalogue.review-providers.update', $provider['id']) }}" autocomplete="off">
            @csrf
            @method('PUT')
            <input type="hidden" name="provider_id" value="{{ $provider['id'] }}">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="review-model-{{ $provider['id'] }}" class="form-label">Review model identifier</label>
                    <input id="review-model-{{ $provider['id'] }}" name="model" class="form-control" maxlength="120" value="{{ $settingValue('model') }}" aria-describedby="review-model-help-{{ $provider['id'] }}">
                    <p id="review-model-help-{{ $provider['id'] }}" class="form-text mb-0">Choose a model available to your account with structured output and, when enabled below, web search support.</p>
                </div>
                <div class="col-md-6">
                    <label for="review-key-{{ $provider['id'] }}" class="form-label">{{ ($provider['has_key'] ?? $provider['configured']) ? 'Replace API key (optional)' : 'API key' }}</label>
                    <input id="review-key-{{ $provider['id'] }}" name="api_key" type="password" class="form-control" maxlength="512" autocomplete="new-password" value="">
                </div>
                <div class="col-md-6">
                    <label for="review-image-model-{{ $provider['id'] }}" class="form-label">Image model identifier (optional)</label>
                    <input id="review-image-model-{{ $provider['id'] }}" name="image_model" class="form-control" maxlength="120" value="{{ $settingValue('image_model') }}" aria-describedby="review-image-help-{{ $provider['id'] }}">
                    <p id="review-image-help-{{ $provider['id'] }}" class="form-text mb-0">Leave blank to disable generated illustrations. Authors can still upload images. Each generated illustration is requested separately and uses the review call allowance.</p>
                </div>
                <div class="col-md-6 d-flex flex-column justify-content-center">
                    <input type="hidden" name="web_search_enabled" value="0">
                    <div class="form-check mb-2">
                        <input id="review-web-{{ $provider['id'] }}" name="web_search_enabled" type="checkbox" class="form-check-input" value="1" @checked($hasOldInput ? old('web_search_enabled') : $provider['web_search_enabled'])>
                        <label for="review-web-{{ $provider['id'] }}" class="form-check-label">Allow web source lookup during review</label>
                    </div>
                    <p class="form-text mb-0">Source lookup can incur provider charges. Retrieved citations are shown with the review so the author can assess them.</p>
                </div>
                @foreach ([
                    'max_output_tokens' => ['Maximum output tokens per review', 512, 16000],
                    'daily_request_limit' => ['Provider calls in past 24 hours — installation limit', 1, 500],
                    'author_daily_request_limit' => ['Provider calls in past 24 hours — per-author limit', 1, 100],
                    'max_active_requests' => ['Maximum active requests per author', 1, 5],
                ] as $field => [$label, $minimum, $maximum])
                    <div class="col-md-6">
                        <label for="review-{{ $field }}-{{ $provider['id'] }}" class="form-label">{{ $label }}</label>
                        <input id="review-{{ $field }}-{{ $provider['id'] }}" name="{{ $field }}" type="number" class="form-control" min="{{ $minimum }}" max="{{ $maximum }}" value="{{ $settingValue($field) }}" required>
                    </div>
                @endforeach
                <div class="col-12">
                    <input type="hidden" name="clear_key" value="0">
                    <div class="form-check">
                        <input id="review-clear-key-{{ $provider['id'] }}" name="clear_key" type="checkbox" class="form-check-input" value="1">
                        <label for="review-clear-key-{{ $provider['id'] }}" class="form-check-label">Remove the stored credential</label>
                    </div>
                </div>
                <div class="col-12">
                    <input type="hidden" name="enabled" value="0">
                    <div class="form-check form-switch">
                        <input id="review-enabled-{{ $provider['id'] }}" name="enabled" type="checkbox" class="form-check-input" role="switch" value="1" @checked($hasOldInput ? old('enabled') : $provider['enabled'])>
                        <label for="review-enabled-{{ $provider['id'] }}" class="form-check-label">Enable AI review with {{ $provider['name'] }}</label>
                    </div>
                </div>
            </div>
            <p class="form-text mt-3">Limits bound review and illustration calls. They are not a prepaid monetary balance. Enabling a provider does not start previously saved review requests.</p>
            <button class="btn btn-primary">Save {{ $provider['name'] }} review settings</button>
        </form>
    </section>
@endforeach
@if ($providers === [])
    <p class="alert alert-info">No AI review provider is installed.</p>
@endif
@endsection
