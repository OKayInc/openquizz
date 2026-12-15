@extends('layouts.account')
@section('title', 'Review question import')
@section('content')
<a href="{{ route('catalogue.imports.index') }}">Back to imports</a>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 my-4">
    <h1 class="h2 mb-0">{{ $provider['name'] ?? $batch->provider_id }} import</h1>
    <a class="btn btn-outline-secondary" href="{{ route('catalogue.imports.show', ['batch' => $batch] + $filters) }}">Refresh status</a>
</div>
@include('catalogue.imports.navigation')
@php($providerEnabled = $provider['enabled'] ?? false)
@php($canPromote = ! $playing && $providerEnabled && ! $batch->requires_enrichment && $batch->status === 'complete')
<div class="module-card mb-4">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 class="h5 mb-0">Import progress</h2>
        <span class="badge text-bg-secondary">{{ $batchStatuses[$batch->status] ?? $batch->status }}</span>
    </div>
    <dl class="row mb-0">
        @if ($batch->source_filename)
            <dt class="col-sm-3">File</dt><dd class="col-sm-9 text-break">{{ $batch->source_filename }}</dd>
        @endif
        <dt class="col-sm-3">Started</dt><dd class="col-sm-9">{{ \App\Support\ViewerTime::format($batch->created_at, \App\Support\ViewerTime::zone(request())) }}</dd>
        <dt class="col-sm-3">Questions</dt><dd class="col-sm-9">{{ $batch->processed_count }} staged{{ $batch->requested_count ? ' of '.$batch->requested_count.' requested' : '' }}</dd>
        <dt class="col-sm-3">Review totals</dt><dd class="col-sm-9">{{ $batch->valid_count }} valid · {{ $batch->invalid_count }} need correction · {{ $batch->duplicate_count }} duplicates</dd>
        <dt class="col-sm-3">Your decisions</dt><dd class="col-sm-9">{{ $batch->imported_count }} added to catalogue · {{ $batch->rejected_count }} rejected</dd>
    </dl>
    @if (in_array($batch->status, ['queued', 'running', 'waiting'], true))
        <p class="alert alert-info mt-3 mb-0">This import is still being processed. Refresh this page to see progress. Questions are fetched in smaller groups with a pause between requests.</p>
    @endif
    @if ($batch->error_message)
        <p class="alert alert-warning mt-3 mb-0 text-break">{{ $batch->error_message }}</p>
    @endif
    @if (! $providerEnabled)
        <p class="alert alert-secondary mt-3 mb-0">This provider is disabled. You can inspect your staged records, but new imports, resuming, and adding questions to the catalogue are unavailable until a system owner enables it.</p>
    @endif
    @if ($remoteProvider && in_array($batch->status, ['paused', 'failed'], true) && $providerEnabled && ! $playing)
        <form method="POST" action="{{ route('catalogue.imports.resume', $batch) }}" class="mt-3">
            @csrf
            <button class="btn btn-outline-primary">Resume import</button>
            <p class="form-text mb-0">Previously staged questions are preserved. Resuming only requests the remaining questions.</p>
        </form>
    @endif
</div>
@if ($batch->requires_enrichment)
    <p class="alert alert-info">These questions require AI review, planned for M6.2.4–M6.2.5. Their wording, answers, category, difficulty, and reuse terms are preserved for review. They cannot be added to the catalogue yet, and no AI polishing has been performed.</p>
@elseif ($batch->status === 'complete')
    <p>Preview each candidate and check its answer, wording, source, and reuse terms. Add accepted questions to your private catalogue, where you can revise them and add graphics. Publishing globally is a separate review step.</p>
@endif
<form method="GET" action="{{ route('catalogue.imports.show', $batch) }}" class="d-flex flex-wrap align-items-end gap-2 mb-4">
    <div class="flex-grow-1">
        <label class="form-label" for="item-status">Question status</label>
        <select class="form-select" name="status" id="item-status">
            <option value="">All statuses</option>
            @foreach ($itemStatuses as $value => $label)
                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <button class="btn btn-primary">Filter</button>
    <a class="btn btn-outline-secondary" href="{{ route('catalogue.imports.show', $batch) }}">Reset</a>
</form>
<form method="POST" action="{{ route('catalogue.imports.actions', $batch) }}">
    @csrf
    <input type="hidden" name="page" value="{{ $items->currentPage() }}">
    @if (isset($filters['status']))
        <input type="hidden" name="status" value="{{ $filters['status'] }}">
    @endif
    <section class="module-card">
        <h2 class="h5">{{ $items->total() }} {{ Str::plural('question', $items->total()) }}</h2>
        @if (! $playing && $items->contains(fn ($item) => ! in_array($item->status, ['imported', 'rejected'], true)))
            <div class="d-flex flex-wrap align-items-end gap-2 mb-2">
                <div>
                    <label class="form-label" for="import-action">Apply to selected questions</label>
                    <select class="form-select" id="import-action" name="action" required>
                        <option value="">Choose an action</option>
                        @if ($canPromote)
                            <option value="promote" @selected(old('action') === 'promote')>Add to my private catalogue</option>
                        @endif
                        <option value="reject" @selected(old('action') === 'reject')>Reject</option>
                    </select>
                </div>
                <button class="btn btn-outline-primary">Apply</button>
            </div>
            <p class="form-text mb-0">Select questions on this page. Only valid candidates marked Needs your review can be added to your catalogue. Rejection preserves the original record.</p>
        @endif
        @forelse ($items as $item)
            @php($prompt = $item->candidate['prompt'] ?? $item->raw_payload['prompt'] ?? $item->raw_payload['question'] ?? null)
            <article class="border-top pt-3 mt-3">
                <div class="d-flex gap-3">
                    @if (! $playing && ! in_array($item->status, ['imported', 'rejected'], true))
                        <div class="form-check mt-1">
                            <input class="form-check-input" type="checkbox" name="item_ids[]" value="{{ $item->id }}" id="select-import-{{ $item->id }}" @checked(is_array(old('item_ids')) && in_array($item->id, old('item_ids'), true))>
                            <label class="visually-hidden" for="select-import-{{ $item->id }}">Select row {{ $item->position }}</label>
                        </div>
                    @endif
                    <div class="flex-grow-1" style="min-width: 0">
                        <div class="d-flex flex-wrap gap-2 align-items-baseline">
                            <span class="small text-secondary">Row {{ $item->position }}</span>
                            <span class="badge text-bg-secondary">{{ $itemStatuses[$item->status] ?? $item->status }}</span>
                        </div>
                        <h3 class="h6 text-break mt-2"><a href="{{ route('catalogue.imports.items.show', [$batch, $item]) }}">{{ is_scalar($prompt) ? Str::limit((string) $prompt, 200) : 'Open source record' }}</a></h3>
                        @if ($item->validation_errors)
                            <ul class="small text-danger mb-2">
                                @foreach (\Illuminate\Support\Arr::flatten($item->validation_errors) as $message)
                                    <li class="text-break">{{ $message }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($item->status === 'imported' && $item->catalogue_version_id)
                            <a href="{{ route('catalogue.show', $item->catalogue_version_id) }}">Open catalogue preview</a>
                        @elseif ($item->status === 'duplicate')
                            <p class="small text-secondary mb-0">This source question is already present in one of your imports.</p>
                        @endif
                    </div>
                </div>
            </article>
        @empty
            <p class="text-secondary mb-0">No questions with this status yet. Refresh the import if it is still running.</p>
        @endforelse
        <div class="mt-3">{{ $items->links() }}</div>
    </section>
</form>
@endsection
