@extends('layouts.account')
@section('title', 'Generation request')
@section('content')
<a href="{{ route('catalogue.generations.index') }}">Back to generation requests</a>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 my-4">
    <h1 class="h2 mb-0">Generation request</h1>
    <a class="btn btn-outline-primary" href="{{ route('catalogue.generations.show', $generation->id) }}">Refresh status</a>
</div>
@include('catalogue.generations.navigation')
@php
    $timezone = \App\Support\ViewerTime::zone(request());
    $canResumeDelivery = \App\Domain\Questions\CatalogueGenerations::deliveryCanResume($generation);
@endphp
<section class="module-card mb-4">
    <h2 class="h4">{{ $statuses[$generation->status] ?? $generation->status }}</h2>
    <p>{{ $generation->amount }} {{ Str::plural('question', $generation->amount) }} · {{ $generation->provider_id }} · {{ $generation->model }}</p>
    <p class="small text-secondary">Requested {{ \App\Support\ViewerTime::format($generation->created_at, $timezone) }}</p>
    @if ($generation->completed_at)
        <p class="small text-secondary">Finished {{ \App\Support\ViewerTime::format($generation->completed_at, $timezone) }}</p>
    @endif
    @if ($generation->next_attempt_at)
        <p>Next attempt: {{ \App\Support\ViewerTime::format($generation->next_attempt_at, $timezone) }}</p>
    @endif
    @if ($generation->error_message)
        <p class="alert alert-warning">{{ $generation->error_message }}</p>
    @endif
    @if ($generation->status === 'outcome_unknown')
        <p>The provider call may have completed and incurred usage, but its result was not saved. This request is not retried automatically. Check the provider's records before deciding whether to create another request.</p>
        <p>If this came from a schedule, check the provider's usage before enabling that schedule again. Re-enabling authorizes a new batch and preserves this request in your generation history.</p>
    @elseif ($canResumeDelivery)
        <p class="alert alert-info">This request has not recorded recent progress. Resuming processing requeues the recorded work and reuses any saved provider result. A provider call with an unknown outcome will not be repeated automatically.</p>
    @elseif (in_array($generation->status, ['queued', 'running', 'waiting', 'staging'], true))
        <p>Work continues in the queue. Refresh this page to see progress.</p>
    @endif
    @if ($generation->usage)
        <dl class="row">
            @foreach (['input_tokens' => 'Input tokens used', 'output_tokens' => 'Output tokens used', 'total_tokens' => 'Total tokens used'] as $key => $label)
                @if (isset($generation->usage[$key]))
                    <dt class="col-sm-6">{{ $label }}</dt><dd class="col-sm-6">{{ number_format($generation->usage[$key]) }}</dd>
                @endif
            @endforeach
        </dl>
    @else
        <p class="small text-secondary">No usage has been reported for this request yet.</p>
    @endif
    <div class="d-flex flex-wrap gap-2">
        @if ($generation->import_batch_id)
            <a class="btn btn-primary" href="{{ route('catalogue.imports.show', $generation->import_batch_id) }}">Open generated questions for review</a>
        @endif
        @if ($generation->status === 'paused' || $canResumeDelivery)
            <form method="POST" action="{{ route('catalogue.generations.resume', $generation->id) }}">
                @csrf
                <button class="btn btn-outline-primary">Resume processing</button>
            </form>
        @endif
        @if (in_array($generation->status, ['queued', 'waiting', 'paused'], true))
            <form method="POST" action="{{ route('catalogue.generations.cancel', $generation->id) }}">
                @csrf
                <button class="btn btn-outline-danger">Cancel remaining work</button>
            </form>
        @endif
        @if (in_array($generation->status, ['failed', 'outcome_unknown', 'cancelled', 'complete'], true))
            <a class="btn btn-outline-secondary" href="{{ route('catalogue.generations.create') }}">Create another request</a>
        @endif
    </div>
</section>
<section class="module-card mb-4">
    <h2 class="h4">Your generation brief</h2>
    @include('catalogue.generations.brief-summary', ['brief' => $generation->input])
</section>
<p class="alert alert-info">Generation produces draft content. Questions and graphics suggestions remain private until AI review and your acceptance. Open a staged question to request its review. Creating a request does not publish questions or change event statistics.</p>
@endsection
