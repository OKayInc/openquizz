@extends('layouts.account')
@section('title', 'AI question reviews')
@section('content')
<a href="{{ route('catalogue.index') }}">Back to catalogue</a>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 my-4">
    <h1 class="h2 mb-0">AI question reviews</h1>
    <a href="{{ route('catalogue.reviews.create') }}" class="btn btn-primary">Request a review</a>
</div>
@include('catalogue.generations.navigation')
<p>Review the accuracy, wording, format and presentation of your questions. AI proposals stay private until you inspect and accept them.</p>
<form method="GET" action="{{ route('catalogue.reviews.index') }}" class="row g-3 align-items-end mb-4">
    <div class="col-sm-8 col-md-5">
        <label for="review-status" class="form-label">Review status</label>
        <select id="review-status" name="status" class="form-select">
            <option value="">All statuses</option>
            @foreach ($statuses as $value => $label)
                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-sm-4 d-flex gap-2">
        <button class="btn btn-primary">Filter</button>
        <a href="{{ route('catalogue.reviews.index') }}" class="btn btn-outline-secondary">Reset</a>
    </div>
</form>
@forelse ($reviews as $entry)
    @php
        $source = $entry->source_snapshot ?? [];
        $prompt = $source['prompt'] ?? ($source['question']['prompt'] ?? null);
        $label = is_string($prompt) && trim($prompt) !== '' ? Str::limit($prompt, 180) : ($entry->catalogue_version_id ? 'Catalogue question' : 'Imported question');
    @endphp
    <article class="module-card mb-3">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
            <h2 class="h5 text-break mb-2"><a href="{{ route('catalogue.reviews.show', $entry->id) }}">{{ $label }}</a></h2>
            <span class="badge {{ $entry->status === 'accepted' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $statuses[$entry->status] ?? $entry->status }}</span>
        </div>
        <p class="small text-secondary mb-0">{{ $entry->catalogue_version_id ? 'Catalogue revision' : 'Imported draft' }} · {{ \App\Support\ViewerTime::format($entry->created_at, \App\Support\ViewerTime::zone(request())) }}</p>
    </article>
@empty
    <section class="module-card">
        <h2 class="h5">No reviews yet</h2>
        <p class="mb-0">Open one of your catalogue questions or imported drafts and choose <strong>Request AI review</strong>.</p>
    </section>
@endforelse
<div class="mt-4">{{ $reviews->links() }}</div>
@endsection
