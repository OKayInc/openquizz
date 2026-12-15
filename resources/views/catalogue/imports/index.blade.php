@extends('layouts.account')
@section('title', 'Question imports')
@section('content')
<a href="{{ route('catalogue.index') }}">Back to catalogue</a>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 my-4">
    <h1 class="h2 mb-0">Question imports</h1>
    @unless ($playing)
        <a class="btn btn-primary" href="{{ route('catalogue.imports.create') }}">Start an import</a>
    @endunless
</div>
@include('catalogue.imports.navigation')
<p>Import a question file or fetch questions from Open Trivia Database. Each import stays private while you review it.</p>
@if ($playing)
    <p class="alert alert-info">Import previews and actions are unavailable while you are registered in a live or paused game.</p>
@endif
<form method="GET" action="{{ route('catalogue.imports.index') }}" class="row g-3 align-items-end mb-4">
    <div class="col-md-5">
        <label class="form-label" for="provider-filter">Provider</label>
        <select class="form-select" name="provider_id" id="provider-filter">
            <option value="">All providers</option>
            @foreach ($providers as $provider)
                <option value="{{ $provider['id'] }}" @selected(($filters['provider_id'] ?? '') === $provider['id'])>{{ $provider['name'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="status-filter">Import status</label>
        <select class="form-select" name="status" id="status-filter">
            <option value="">All statuses</option>
            @foreach ($batchStatuses as $value => $label)
                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3 d-flex gap-2">
        <button class="btn btn-primary flex-grow-1">Filter</button>
        <a class="btn btn-outline-secondary" href="{{ route('catalogue.imports.index') }}">Reset</a>
    </div>
</form>
<section class="module-card">
    <h2 class="h5">{{ $batches->total() }} {{ Str::plural('import', $batches->total()) }}</h2>
    @forelse ($batches as $batch)
        <article class="border-top pt-3 mt-3">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h3 class="h6 mb-0 text-break">
                    @if ($playing)
                        {{ $providers[$batch->provider_id]['name'] ?? $batch->provider_id }}
                    @else
                        <a href="{{ route('catalogue.imports.show', $batch) }}">{{ $providers[$batch->provider_id]['name'] ?? $batch->provider_id }}</a>
                    @endif
                </h3>
                <span class="badge text-bg-secondary">{{ $batchStatuses[$batch->status] ?? $batch->status }}</span>
            </div>
            @if ($batch->source_filename)
                <p class="text-break mt-2 mb-1">{{ $batch->source_filename }}</p>
            @endif
            <p class="small text-secondary mt-2 mb-1">{{ \App\Support\ViewerTime::format($batch->created_at, \App\Support\ViewerTime::zone(request())) }}</p>
            <p class="small mb-0">{{ $batch->processed_count }} staged · {{ $batch->imported_count }} added to catalogue · {{ $batch->invalid_count }} need correction · {{ $batch->duplicate_count }} duplicates</p>
            @if ($batch->requires_enrichment)
                <p class="small text-secondary mt-1 mb-0">AI review is required before these questions can enter your catalogue.</p>
            @endif
        </article>
    @empty
        <p class="text-secondary mb-0">No imports found. Start an import to stage questions for review.</p>
    @endforelse
    <div class="mt-3">{{ $batches->links() }}</div>
</section>
@endsection
