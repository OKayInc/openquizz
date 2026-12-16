@extends('layouts.account')
@section('title', $destinationEvent ? 'Include from catalogue' : 'Question catalogue')
@section('content')
@if ($destinationEvent)
    <a href="{{ route('events.questions.index', $destinationEvent) }}">Back to question bank</a>
@else
    <a href="{{ route('dashboard') }}">Back to dashboard</a>
@endif
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 my-4">
    <h1 class="h2 mb-0">{{ $destinationEvent ? 'Include from catalogue' : 'Question catalogue' }}</h1>
    @unless ($destinationEvent)
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary" href="{{ route('catalogue.imports.index') }}">Imports</a>
            @unless ($playing)
                <a class="btn btn-outline-primary" href="{{ route('catalogue.generations.index') }}">AI generation</a>
                <a class="btn btn-outline-primary" href="{{ route('catalogue.reviews.index') }}">AI reviews</a>
            @endunless
            <a class="btn btn-primary" href="{{ route('catalogue.questions.create') }}">Create question</a>
        </div>
    @endunless
</div>
@if ($destinationEvent)
    <p class="alert alert-info text-break">Choose a question for <strong>{{ $destinationEvent->name }}</strong>. Preview it, then include an independent copy in this draft event.</p>
@endif
<nav class="nav nav-pills gap-2 mb-3" aria-label="Catalogue sections">
    <a class="nav-link @if ($scope === 'mine') active @endif" href="{{ route('catalogue.index', $selectionParameters) }}">My catalogue</a>
    @unless ($playing)
        <a class="nav-link @if ($scope === 'global') active @endif" href="{{ route('catalogue.index', ['scope' => 'global'] + $selectionParameters) }}">Global catalogue</a>
        @can('access-system')
            <a class="nav-link @if ($scope === 'review') active @endif" href="{{ route('catalogue.index', ['scope' => 'review'] + $selectionParameters) }}">Review submissions</a>
        @endcan
    @endunless
    @if (! $destinationEvent)
        @can('access-system')
            <a class="nav-link" href="{{ route('catalogue.providers.index') }}">Manage providers</a>
        @endcan
    @endif
</nav>
@if ($playing)
    <p class="alert alert-info">Global questions are unavailable while you are registered in a live or paused game.</p>
@endif
@if ($scope === 'mine')
    @if ($destinationEvent)
        <p>Choose an active free question from your catalogue, or browse the global catalogue for published free questions.</p>
    @else
        <p>Create questions here or choose <strong>Save to my catalogue</strong> in an event’s question bank. Open a preview to revise a question or submit it for global review.</p>
    @endif
@elseif ($scope === 'global')
    <p>Preview a free question and add an independent copy to a draft event or your catalogue. Paid entries are listed for reference only.</p>
@else
    <p>Review the answers, sources, reuse terms and images before publishing a submission for other hosts.</p>
@endif
<form class="row g-3 mb-4 align-items-end" method="GET" action="{{ route('catalogue.index') }}">
    <input type="hidden" name="scope" value="{{ $scope }}">
    @if ($destinationEvent)
        <input type="hidden" name="destination_event_id" value="{{ $destinationEvent->id }}">
    @endif
    <div class="col-md-9">
        <label class="form-label" for="search">Prompt, category or tag</label>
        <input class="form-control" type="search" id="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}">
    </div>
    <div class="col-md-3 d-flex gap-2">
        <button class="btn btn-primary flex-grow-1">Search</button>
        <a class="btn btn-outline-secondary" href="{{ route('catalogue.index', ['scope' => $scope] + $selectionParameters) }}">Reset</a>
    </div>
    @foreach (['category' => ['Category', 120], 'subcategory' => ['Subcategory', 120], 'language' => ['Original language', 35]] as $name => [$label, $limit])
        <div class="col-sm-6 col-lg-2">
            <label class="form-label" for="filter-{{ $name }}">{{ $label }}</label>
            <input class="form-control" id="filter-{{ $name }}" name="{{ $name }}" maxlength="{{ $limit }}" value="{{ $filters[$name] ?? '' }}">
        </div>
    @endforeach
    <div class="col-sm-6 col-lg-2">
        <label class="form-label" for="access">Access</label>
        <select id="access" class="form-select" name="access">
            <option value="">All</option>
            <option value="free" @selected(($filters['access'] ?? '') === 'free')>Free</option>
            <option value="paid" @selected(($filters['access'] ?? '') === 'paid')>Paid</option>
        </select>
    </div>
    <div class="col-sm-6 col-lg-2">
        <label class="form-label" for="difficulty">Author rating</label>
        <select class="form-select" id="difficulty" name="difficulty">
            <option value="">All</option>
            @foreach (['easy', 'medium', 'hard'] as $level)
                <option value="{{ $level }}" @selected(($filters['difficulty'] ?? '') === $level)>{{ ucfirst($level) }}</option>
            @endforeach
        </select>
    </div>
    @if ($scope === 'mine')
        <div class="col-sm-6 col-lg-2">
            <label class="form-label" for="status">Status</label>
            <select id="status" name="status" class="form-select">
                @foreach (['active' => 'Active', 'all' => 'All statuses', 'private' => 'Private', 'pending' => 'Pending review', 'published' => 'Published', 'rejected' => 'Rejected', 'retired' => 'Retired'] as $key => $label)
                    <option value="{{ $key }}" @selected(($filters['status'] ?? 'active') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    @endif
</form>
@if ($scope === 'mine' && ! $destinationEvent)
    <form method="POST" action="{{ route('catalogue.bulk') }}" data-catalogue-bulk>
        @csrf
        <input type="hidden" name="submission_key" value="{{ old('submission_key', (string) Str::uuid7()) }}">
@endif
<section class="module-card">
    <h2 class="h5">{{ $versions->total() }} {{ Str::plural('question', $versions->total()) }}</h2>
    @if ($scope === 'mine' && ! $destinationEvent && $versions->isNotEmpty())
        <div class="d-flex flex-wrap align-items-end gap-3 mb-2">
            <div class="form-check mb-2" data-select-page-control hidden>
                <input class="form-check-input" type="checkbox" id="select-page" data-select-page>
                <label class="form-check-label" for="select-page">Select this page</label>
            </div>
            <div>
                <label class="form-label" for="bulk-action">Apply to selected questions</label>
                <select class="form-select" id="bulk-action" name="action" required>
                    <option value="">Choose an action</option>
                    <option value="submit">Submit for global review</option>
                    <option value="duplicate">Duplicate privately</option>
                    <option value="retire">Retire</option>
                </select>
            </div>
            <button class="btn btn-outline-primary">Apply</button>
            <span class="small text-secondary mb-2" data-selected-count aria-live="polite"></span>
        </div>
        <p class="form-text mb-0">Actions apply to the selected questions on this page. Submission requires private questions with sources and licences. Retirement also removes published versions from the global catalogue.</p>
    @endif
    @forelse ($versions as $version)
        @php($summary = $summaries[$version->id] ?? null)
        <article class="border-top pt-3 mt-3">
            <div class="d-flex gap-3">
                @if ($scope === 'mine' && ! $destinationEvent)
                    <div class="form-check mt-1">
                        <input id="select-{{ $version->id }}" class="form-check-input" type="checkbox" name="version_ids[]" value="{{ $version->id }}" @checked(is_array(old('version_ids')) && in_array($version->id, old('version_ids'), true))>
                        <label class="visually-hidden" for="select-{{ $version->id }}">Select {{ Str::limit($version->prompt, 120) }}</label>
                    </div>
                @endif
                <div class="flex-grow-1" style="min-width: 0">
                    <div class="d-flex flex-wrap gap-2 align-items-baseline">
                        <span class="badge text-bg-secondary">{{ ucfirst($version->access) }}</span>
                        <span class="small text-secondary text-break">{{ $version->category ?? 'Uncategorized' }}{{ $version->subcategory ? ' / '.$version->subcategory : '' }} · {{ str_replace('_', ' ', ucfirst($version->answer_type)) }} · Original language: {{ $version->language ?? 'unspecified' }} · Version {{ $version->revision }} · {{ ucfirst($version->status) }}</span>
                    </div>
                    <h3 class="h6 mt-2 text-break"><a href="{{ route('catalogue.show', ['version' => $version] + $selectionParameters) }}">{{ Str::limit($version->prompt, 200) }}</a></h3>
                    @if ($version->tags)
                        <p class="small mb-1 text-break">{{ $version->tags }}</p>
                    @endif
                    @if ($summary)
                        <p class="small text-secondary mb-0">
                            {{ $summary['appearances'] }} {{ Str::plural('appearance', $summary['appearances']) }} ·
                            {{ $summary['accuracy'] === null ? 'No accuracy data' : $summary['accuracy'].'% correct' }} ·
                            Author rating {{ ucfirst($version->difficulty ?? 'unrated') }} ·
                            Gameplay rating {{ ucfirst($summary['automatic'] ?? 'unrated') }}
                        </p>
                    @endif
                    @if ($scope === 'mine' && ! $destinationEvent && $version->status !== 'pending')
                        <a href="{{ route('catalogue.questions.edit', $version) }}" class="btn btn-outline-secondary btn-sm mt-2">{{ $version->status === 'retired' ? 'Restore as a new revision' : 'Edit as a new revision' }}</a>
                    @endif
                </div>
            </div>
        </article>
    @empty
        <p class="mb-0 text-secondary">No questions found in this section.</p>
    @endforelse
    <div class="mt-3">{{ $versions->links() }}</div>
</section>
@if ($scope === 'mine' && ! $destinationEvent)
    </form>
@endif
@endsection
