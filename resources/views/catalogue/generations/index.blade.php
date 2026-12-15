@extends('layouts.account')
@section('title', 'AI generation')
@section('content')
<a href="{{ route('catalogue.index') }}">Back to catalogue</a>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 my-4">
    <h1 class="h2 mb-0">AI generation</h1>
    <a href="{{ route('catalogue.generations.create') }}" class="btn btn-primary">Generate questions</a>
</div>
@include('catalogue.generations.navigation')
<p>Follow your generation requests and open their private import batches for review. Generated questions wait for AI validation and acceptance before they can enter the catalogue.</p>
<form class="d-flex flex-wrap align-items-end gap-2 mb-4" method="GET" action="{{ route('catalogue.generations.index') }}">
    <div>
        <label for="generation-filter-status" class="form-label">Request status</label>
        <select id="generation-filter-status" name="status" class="form-select">
            <option value="">All statuses</option>
            @foreach ($statuses as $status => $label)
                <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <button class="btn btn-outline-primary">Filter</button>
</form>
<section class="module-card">
    <h2 class="h5">{{ $generations->total() }} {{ Str::plural('request', $generations->total()) }}</h2>
    @forelse ($generations as $generation)
        <article class="border-top pt-3 mt-3">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <h3 class="h5 text-break"><a href="{{ route('catalogue.generations.show', $generation->id) }}">{{ $generation->input['topic'] ?? 'Generation request' }}</a></h3>
                    <p class="mb-1">{{ $generation->amount }} {{ Str::plural('question', $generation->amount) }} · {{ $generation->provider_id }} · {{ $generation->model }}</p>
                    <p class="small text-secondary mb-1">Requested {{ \App\Support\ViewerTime::format($generation->created_at, \App\Support\ViewerTime::zone(request())) }}</p>
                </div>
                <span class="badge text-bg-secondary">{{ $statuses[$generation->status] ?? $generation->status }}</span>
            </div>
            @if ($generation->error_message)
                <p class="small mb-1">{{ $generation->error_message }}</p>
            @endif
            @if ($generation->import_batch_id)
                <a href="{{ route('catalogue.imports.show', $generation->import_batch_id) }}">Open generated questions for review</a>
            @endif
        </article>
    @empty
        <p class="mb-0">You have not requested any AI-generated questions.</p>
    @endforelse
    {{ $generations->links() }}
</section>
@endsection
