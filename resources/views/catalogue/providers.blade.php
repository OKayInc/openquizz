@extends('layouts.account')
@section('title', 'Catalogue providers')
@section('content')
<a href="{{ route('catalogue.index') }}">Back to catalogue</a>
<h1 class="h2 my-4">Catalogue providers</h1>
@include('catalogue.imports.navigation')
<p>Enable the import formats and sources available to authors. These settings apply to future import work and catalogue acceptance; existing private import records remain available to their authors.</p>
<p class="alert alert-info">Open Trivia Database and AI-generated questions require AI review and human acceptance before entering the catalogue. <a href="{{ route('catalogue.review-providers.index') }}">Configure review processing</a> separately from importing or generating drafts.</p>
<div class="row g-4">
    @foreach ($providers as $provider)
        @php($hasOldInput = old('provider_id') === $provider['id'])
        <div class="col-lg-6">
            <section class="module-card h-100">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <h2 class="h4 mb-0">{{ $provider['name'] }}</h2>
                    <span class="badge {{ $provider['enabled'] ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $provider['enabled'] ? 'Enabled' : 'Disabled' }}</span>
                </div>
                <p class="small text-secondary mt-2 mb-2">Version {{ $provider['version'] }}</p>
                <p class="small">Capabilities: {{ implode(', ', array_map(fn ($capability) => str_replace('_', ' ', $capability), $provider['capabilities'])) }}</p>
                @if ($provider['extensions'])
                    <p class="small">Accepted files: {{ implode(', ', array_map(fn ($extension) => '.'.$extension, $provider['extensions'])) }} · Up to {{ $provider['config']['max_file_kib'] ?? 2048 }} KiB per file</p>
                @endif
                @if ($provider['requires_enrichment'])
                    <p class="small text-secondary">Imported questions wait for AI review and your acceptance before entering the catalogue.</p>
                @endif
                @if ($provider['generation'] ?? false)
                    <a class="btn btn-primary" href="{{ route('catalogue.ai-providers.index') }}">Configure AI account, model and limits</a>
                @else
                <form method="POST" action="{{ route('catalogue.providers.update', $provider['id']) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="provider_id" value="{{ $provider['id'] }}">
                    <input type="hidden" name="enabled" value="0">
                    <div class="form-check form-switch mb-3">
                        <input type="checkbox" class="form-check-input" role="switch" name="enabled" value="1" id="provider-enabled-{{ $provider['id'] }}" @checked($hasOldInput ? old('enabled') : $provider['enabled'])>
                        <label class="form-check-label" for="provider-enabled-{{ $provider['id'] }}">Enable {{ $provider['name'] }}</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="provider-limit-{{ $provider['id'] }}">Maximum questions per import</label>
                        <input type="number" class="form-control" name="max_batch_size" id="provider-limit-{{ $provider['id'] }}" min="1" max="1000" value="{{ $hasOldInput ? old('max_batch_size', $provider['max_batch_size']) : $provider['max_batch_size'] }}" required>
                        <div class="form-text">Choose a limit from 1 to 1,000 questions.</div>
                    </div>
                    @if ($provider['extensions'])
                        <div class="mb-3">
                            <label class="form-label" for="provider-file-limit-{{ $provider['id'] }}">Maximum file size (KiB)</label>
                            <input type="number" class="form-control" name="max_file_kib" id="provider-file-limit-{{ $provider['id'] }}" min="1" max="2048" value="{{ $hasOldInput ? old('max_file_kib', $provider['config']['max_file_kib'] ?? 2048) : ($provider['config']['max_file_kib'] ?? 2048) }}" required>
                            <div class="form-text">Choose a limit from 1 to 2,048 KiB (2 MiB).</div>
                        </div>
                    @endif
                    <button class="btn btn-primary">Save {{ $provider['name'] }} settings</button>
                </form>
                @endif
            </section>
        </div>
    @endforeach
</div>
<p class="small text-secondary mt-4 mb-0">Additional providers are installed through a reviewed application update. Provider management does not expose authors’ private imports.</p>
@endsection
