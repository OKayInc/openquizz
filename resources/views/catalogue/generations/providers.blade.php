@extends('layouts.account')
@section('title', 'AI provider settings')
@section('content')
<a href="{{ route('catalogue.index') }}">Back to catalogue</a>
<h1 class="h2 my-4">AI provider settings</h1>
@include('catalogue.generations.navigation')
<p>Configure a provider account and model for native question generation. Generation is disabled until you supply a credential and explicitly enable it. Requests use this provider account and can incur API charges.</p>
<p>Keys are encrypted and never shown after saving. Leave the key field empty to keep its current value. Model availability and pricing depend on the provider account; choose a model supporting structured output.</p>
<p><a href="{{ route('system.mcp-clients.index') }}">Manage ChatGPT and MCP clients</a> to connect an external app instead. A ChatGPT connection uses its own sign-in authorization and does not require the external app to receive this provider key.</p>
@foreach ($providers as $provider)
    @php
        $hasOldInput = old('provider_id') === $provider['id'];
        $settingValue = function (string $field) use ($provider, $hasOldInput): string {
            $value = $hasOldInput ? old($field, $provider[$field] ?? '') : ($provider[$field] ?? '');
            return is_scalar($value) ? (string) $value : '';
        };
    @endphp
    <section class="module-card mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 class="h4 mb-0">{{ $provider['name'] }}</h2>
            <span class="badge {{ $provider['enabled'] ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $provider['enabled'] ? 'Enabled' : 'Disabled' }}</span>
        </div>
        <p class="small text-secondary mt-2">Credential: {{ $provider['configured'] ? 'Configured' : 'Not configured' }}</p>
        <form method="POST" action="{{ route('catalogue.ai-providers.update', $provider['id']) }}" autocomplete="off">
            @csrf
            @method('PUT')
            <input type="hidden" name="provider_id" value="{{ $provider['id'] }}">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="ai-model-{{ $provider['id'] }}" class="form-label">Model identifier</label>
                    <input id="ai-model-{{ $provider['id'] }}" name="model" class="form-control" maxlength="120" value="{{ $settingValue('model') }}" placeholder="For example: gpt-6.1-terra" required>
                </div>
                <div class="col-md-6">
                    <label for="ai-key-{{ $provider['id'] }}" class="form-label">{{ $provider['configured'] ? 'Replace API key (optional)' : 'API key' }}</label>
                    <input id="ai-key-{{ $provider['id'] }}" name="api_key" type="password" class="form-control" maxlength="512" autocomplete="new-password" value="">
                </div>
                <div class="col-12">
                    <input type="hidden" name="clear_key" value="0">
                    <div class="form-check">
                        <input id="ai-clear-key-{{ $provider['id'] }}" name="clear_key" type="checkbox" class="form-check-input" value="1">
                        <label for="ai-clear-key-{{ $provider['id'] }}" class="form-check-label">Remove the stored credential</label>
                    </div>
                </div>
                @foreach ([
                    'max_batch_size' => ['Maximum questions per request', 1, 10],
                    'max_output_tokens' => ['Maximum output tokens per call', 512, 16000],
                    'daily_request_limit' => ['Provider calls in past 24 hours — installation limit', 1, 500],
                    'author_daily_request_limit' => ['Provider calls in past 24 hours — per-author limit', 1, 100],
                    'max_active_requests' => ['Maximum active requests per author', 1, 5],
                ] as $field => [$label, $minimum, $maximum])
                    <div class="col-md-6">
                        <label for="ai-{{ $field }}-{{ $provider['id'] }}" class="form-label">{{ $label }}</label>
                        <input id="ai-{{ $field }}-{{ $provider['id'] }}" name="{{ $field }}" type="number" class="form-control" min="{{ $minimum }}" max="{{ $maximum }}" value="{{ $settingValue($field) }}" required>
                    </div>
                @endforeach
                <div class="col-12">
                    <input type="hidden" name="enabled" value="0">
                    <div class="form-check form-switch">
                        <input id="ai-enabled-{{ $provider['id'] }}" name="enabled" type="checkbox" class="form-check-input" role="switch" value="1" @checked($hasOldInput ? old('enabled') : $provider['enabled'])>
                        <label for="ai-enabled-{{ $provider['id'] }}" class="form-check-label">Enable generation with {{ $provider['name'] }}</label>
                    </div>
                </div>
            </div>
            <p class="form-text mt-3">Limits apply to manual, integration and scheduled generation. Output tokens include model reasoning when applicable. Usage totals are recorded when reported; these limits do not represent a prepaid monetary balance.</p>
            <button class="btn btn-primary">Save {{ $provider['name'] }} settings</button>
        </form>
    </section>
@endforeach
@if ($providers === [])
    <p class="alert alert-info">No native AI provider is installed.</p>
@endif
@endsection
