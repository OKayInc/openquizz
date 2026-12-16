@extends('layouts.account')
@section('title', 'Review imported question')
@section('content')
<a href="{{ route('catalogue.imports.show', $batch) }}">Back to import</a>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 my-4">
    <h1 class="h2 mb-0">Review imported question</h1>
    <span class="badge text-bg-secondary">{{ $itemStatuses[$item->status] ?? $item->status }}</span>
</div>
<p class="text-secondary text-break">{{ $provider['name'] ?? $batch->provider_id }} · Row {{ $item->position }}</p>
@if ($batch->requires_enrichment && $item->status !== 'imported')
    <p class="alert alert-info">Awaiting AI review. This is a normalized source preview. Request an AI review, inspect the findings and accept the final question before adding it to your catalogue.</p>
@else
    <p>Compare the candidate with its source. Check the answer, wording, and reuse terms before accepting it. Structural validation does not establish factual accuracy.</p>
@endif
@if ($item->validation_errors)
    <div class="alert alert-warning">
        <h2 class="h6">Validation issues</h2>
        <ul class="mb-0">
            @foreach (\Illuminate\Support\Arr::flatten($item->validation_errors) as $message)
                <li class="text-break">{{ $message }}</li>
            @endforeach
        </ul>
        <p class="mt-2 mb-0">Request an AI review to propose corrections, or correct the source file and upload it again. This original record is preserved.</p>
    </div>
@endif
@if ($item->status === 'imported' && $item->catalogue_version_id)
    <p class="alert alert-success">This question has been added to your private catalogue. <a href="{{ route('catalogue.show', $item->catalogue_version_id) }}">Open the catalogue preview</a> to edit it or submit it for global review.</p>
@elseif ($item->status === 'duplicate')
    <p class="alert alert-secondary">This source question is already present in one of your imports. A duplicate cannot create another catalogue question.</p>
@elseif ($item->status === 'rejected')
    <p class="alert alert-secondary">You rejected this candidate. Its original source and review record are preserved.</p>
@endif
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <section class="module-card h-100">
            <h2 class="h4">Catalogue candidate</h2>
            @if ($item->candidate)
                <h3 class="h5 text-break">{{ $preview['prompt'] }}</h3>
                <p class="small text-secondary">{{ str_replace('_', ' ', ucfirst($preview['answer_type'])) }}</p>
                @if ($preview['options'])
                    <ol type="A">
                        @foreach ($preview['options'] as $position => $option)
                            <li class="mb-2 text-break">{{ $option }} @if ($preview['correct_option'] === $position) <span class="badge text-bg-success">Source answer</span> @endif</li>
                        @endforeach
                    </ol>
                @else
                    <p class="text-break"><strong>Source answer:</strong> {{ $preview['exact_answer'] }}</p>
                    @if ($preview['alternative_answers'] !== 'Unspecified')
                        <p class="text-break"><strong>Also accepted:</strong> {{ $preview['alternative_answers'] }}</p>
                    @endif
                @endif
                <dl class="row mb-0">
                    @foreach ($preview['fields'] as $label => $value)
                        <dt class="col-sm-5">{{ $label }}</dt>
                        <dd class="col-sm-7 text-break" style="white-space: pre-wrap">{{ $value }}</dd>
                    @endforeach
                </dl>
                <details class="mt-3">
                    <summary>Normalized fields</summary>
                    <pre class="small mt-2 mb-0" style="white-space: pre-wrap; overflow-wrap: anywhere; max-height: 28rem; overflow: auto"><code>{{ $candidateJson }}</code></pre>
                </details>
            @else
                <p class="text-secondary mb-0">A candidate could not be prepared. Check the validation issues and the original source record.</p>
            @endif
        </section>
    </div>
    <div class="col-lg-6">
        <section class="module-card h-100">
            <h2 class="h4">Original source record</h2>
            <p class="small">The provider’s record is preserved exactly as staged. Encoded characters may appear here; the candidate shows the decoded text.</p>
            <pre class="small mb-0" style="white-space: pre-wrap; overflow-wrap: anywhere; max-height: 38rem; overflow: auto"><code>{{ $rawJson }}</code></pre>
            @if ($item->provenance)
                <h3 class="h5 mt-4">Source and changes</h3>
                <dl class="row mb-0">
                    @foreach (['provider' => 'Provider', 'provider_version' => 'Provider version', 'source' => 'Source', 'source_url' => 'Source address', 'licence' => 'Licence', 'licence_url' => 'Licence address', 'source_category' => 'Source category', 'source_difficulty' => 'Source difficulty', 'source_type' => 'Source question type'] as $key => $label)
                        @if (isset($item->provenance[$key]) && is_scalar($item->provenance[$key]))
                            <dt class="col-sm-5">{{ $label }}</dt><dd class="col-sm-7 text-break">{{ $item->provenance[$key] }}</dd>
                        @endif
                    @endforeach
                </dl>
                @if (is_array($item->provenance['transformations'] ?? null))
                    <h4 class="h6 mt-3">Normalization applied</h4>
                    <ul class="small mb-0">
                        @foreach ($item->provenance['transformations'] as $change)
                            @if (is_scalar($change))
                                <li class="text-break">{{ $change }}</li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            @endif
        </section>
    </div>
</div>
@if (! $playing && ! in_array($item->status, ['imported', 'rejected'], true))
    @if (in_array($item->status, ['pending_ai', 'pending_review', 'invalid'], true))
        <div class="d-flex flex-wrap gap-2 mb-3">
            <a class="btn btn-primary" href="{{ route('catalogue.reviews.create', ['target_type' => 'import_item', 'target_id' => $item->id]) }}">Request AI review</a>
            <a class="btn btn-outline-secondary" href="{{ route('catalogue.reviews.index') }}">View my AI reviews</a>
        </div>
    @endif
    <form method="POST" action="{{ route('catalogue.imports.actions', $batch) }}" class="d-flex flex-wrap gap-2">
        @csrf
        <input type="hidden" name="from_item" value="1">
        <input type="hidden" name="item_ids[]" value="{{ $item->id }}">
        @if ($item->status === 'pending_review' && ! $batch->requires_enrichment && $batch->status === 'complete' && ($provider['enabled'] ?? false))
            <button class="btn btn-primary" name="action" value="promote">Add to my private catalogue</button>
        @endif
        <button class="btn btn-outline-danger" name="action" value="reject">Reject candidate</button>
    </form>
@endif
@if (! ($provider['enabled'] ?? false))
    <p class="alert alert-secondary mt-3">This provider is disabled. Adding questions to the catalogue is unavailable until a system owner enables it.</p>
@endif
@endsection
