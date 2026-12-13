@extends('layouts.account')
@section('title', 'Question catalogue')
@section('content')
<a href="{{ route('dashboard') }}">Back to dashboard</a>
<h1 class="h2 my-4">Question catalogue</h1>
<nav class="nav nav-pills gap-2 mb-3" aria-label="Catalogue sections">
    <a class="nav-link @if ($scope === 'mine') active @endif" href="{{ route('catalogue.index') }}">My catalogue</a>
    @unless ($playing)
        <a class="nav-link @if ($scope === 'global') active @endif" href="{{ route('catalogue.index', ['scope' => 'global']) }}">Global catalogue</a>
        @can('access-system')
            <a class="nav-link @if ($scope === 'review') active @endif" href="{{ route('catalogue.index', ['scope' => 'review']) }}">Review submissions</a>
        @endcan
    @endunless
</nav>
@if ($playing)
    <p class="alert alert-info">Global questions are unavailable while you are registered in a live or paused game.</p>
@endif
@if ($scope === 'mine')
    <p>Choose <strong>Save to my catalogue</strong> in an event’s question bank to create a private entry or a new version. Open an entry here to see previous versions or submit it for review.</p>
@elseif ($scope === 'global')
    <p>Preview a free question and add an independent copy to a draft event. Paid entries are listed for reference only.</p>
@else
    <p>Review the answers, source, reuse terms and images before publishing a submission for other hosts.</p>
@endif
<form class="row g-3 mb-4 align-items-end" method="GET" action="{{ route('catalogue.index') }}">
    <input type="hidden" name="scope" value="{{ $scope }}">
    <div class="col-lg-4">
        <label class="form-label" for="search">Prompt, category or tag</label>
        <input class="form-control" type="search" id="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}">
    </div>
    <div class="col-sm-6 col-lg-2">
        <label class="form-label" for="category">Category</label>
        <input class="form-control" id="category" name="category" maxlength="120" value="{{ $filters['category'] ?? '' }}">
    </div>
    <div class="col-sm-6 col-lg-2">
        <label class="form-label" for="access">Access</label>
        <select id="access" class="form-select" name="access">
            <option value="">All</option>
            <option value="free" @selected(($filters['access'] ?? '') === 'free')>Free</option>
            <option value="paid" @selected(($filters['access'] ?? '') === 'paid')>Paid</option>
        </select>
    </div>
    <div class="col-sm-6 col-lg-2">
        <label class="form-label" for="difficulty">Host rating</label>
        <select class="form-select" id="difficulty" name="difficulty">
            <option value="">All</option>
            @foreach (['easy', 'medium', 'hard'] as $level)
                <option value="{{ $level }}" @selected(($filters['difficulty'] ?? '') === $level)>{{ ucfirst($level) }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-lg-2"><button class="btn btn-primary w-100">Search</button></div>
</form>
<section class="module-card">
    <h2 class="h5">{{ $versions->total() }} {{ Str::plural('question', $versions->total()) }}</h2>
    @forelse ($versions as $version)
        @php($summary = $summaries[$version->id] ?? null)
        <article class="border-top pt-3 mt-3">
            <div class="d-flex flex-wrap gap-2 align-items-baseline">
                <span class="badge text-bg-secondary">{{ ucfirst($version->access) }}</span>
                <span class="small text-secondary text-break">{{ $version->category ?? 'Uncategorized' }} · {{ str_replace('_', ' ', ucfirst($version->answer_type)) }} · Version {{ $version->revision }} · {{ ucfirst($version->status) }}</span>
            </div>
            <h3 class="h6 mt-2 text-break"><a href="{{ route('catalogue.show', $version) }}">{{ Str::limit($version->prompt, 200) }}</a></h3>
            @if ($version->tags)
                <p class="small mb-1 text-break">{{ $version->tags }}</p>
            @endif
            @if ($summary)
                <p class="small text-secondary mb-0">
                    {{ $summary['appearances'] }} {{ Str::plural('appearance', $summary['appearances']) }} ·
                    {{ $summary['accuracy'] === null ? 'No accuracy data' : $summary['accuracy'].'% correct' }} ·
                    {{ ucfirst($version->difficulty ?? $summary['difficulty'] ?? 'Unrated') }}
                </p>
            @endif
        </article>
    @empty
        <p class="mb-0 text-secondary">No questions found in this section.</p>
    @endforelse
    <div class="mt-3">{{ $versions->links() }}</div>
</section>
@endsection
