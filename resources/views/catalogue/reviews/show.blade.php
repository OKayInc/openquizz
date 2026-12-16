@extends('layouts.account')
@section('title', 'AI review result')
@section('content')
<a href="{{ route('catalogue.reviews.index') }}">Back to AI reviews</a>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 my-4">
    <h1 class="h2 mb-0">AI review result</h1>
    <span class="badge {{ $review->status === 'accepted' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $statuses[$review->status] ?? $review->status }}</span>
</div>
@include('catalogue.generations.navigation')
@php
    $ready = ($provider['enabled'] ?? false) && ($provider['configured'] ?? false);
    $hasResult = is_array($detail['proposal'] ?? null);
    $canResumeDelivery = \App\Domain\Questions\CatalogueReviews::deliveryCanResume($review);
    $canStart = in_array($review->status, ['awaiting_provider', 'paused'], true) || $canResumeDelivery;
    $graphic = is_array($detail['graphic'] ?? null) ? $detail['graphic'] : [];
    $graphicStatus = is_string($graphic['status'] ?? null) ? $graphic['status'] : 'none';
    $canResumeGraphic = $review->status === 'complete' && is_string($review->graphic_submission_key) && is_string($review->graphic_prompt)
        && ($graphicStatus === 'paused' || \App\Domain\Questions\CatalogueReviews::deliveryCanResume($review, true));
@endphp
<p class="small text-secondary">Requested {{ \App\Support\ViewerTime::format($review->created_at, \App\Support\ViewerTime::zone(request())) }} · {{ $provider['name'] ?? $review->provider_id }}{{ $review->model ? ' · '.$review->model : '' }}</p>
@if ($review->error_message)
    <p class="alert alert-warning text-break">{{ $review->error_message }}</p>
@endif
@if ($review->status === 'awaiting_provider')
    <p class="alert alert-info">Your request is saved. Starting the review sends this question, its selected checks and your supplied reference material to the configured AI provider.</p>
@elseif ($review->status === 'waiting')
    <p class="alert alert-info">The provider asked us to wait before retrying.
        @if ($review->next_attempt_at)Processing can resume from {{ \App\Support\ViewerTime::format($review->next_attempt_at, \App\Support\ViewerTime::zone(request())) }}.@endif
        <a href="{{ route('catalogue.reviews.show', $review->id) }}">Refresh this page</a> to check progress.
    </p>
@elseif (in_array($review->status, ['queued', 'running', 'processing'], true))
    <p class="alert alert-info">The review is being processed. <a href="{{ route('catalogue.reviews.show', $review->id) }}">Refresh this page</a> to check its progress.</p>
@elseif ($review->status === 'outcome_unknown')
    <p class="alert alert-warning">The provider may have processed this request and incurred usage. It will not be retried automatically. Ask a system owner to inspect provider usage before submitting a replacement review.</p>
@elseif ($review->status === 'failed')
    <p class="alert alert-secondary">This review did not produce an acceptable result. Correct the reported issue before requesting another review.</p>
@elseif ($review->status === 'rejected')
    <p class="alert alert-secondary">You rejected this proposal. The original question and its history have been preserved.</p>
@elseif ($review->status === 'accepted')
    <p class="alert alert-success">You accepted this review into your private catalogue.
        @if ($review->accepted_version_id)<a href="{{ route('catalogue.show', $review->accepted_version_id) }}">Open the accepted question</a>.@endif
        Global sharing requires the separate publication review.
    </p>
@endif
@if ($canStart)
    <section class="module-card mb-4">
        <h2 class="h5">{{ $review->status === 'awaiting_provider' ? 'Start AI processing' : 'Resume processing' }}</h2>
        @if ($ready)
            <p>Review processing uses the configured provider account and can incur API charges. Saved provider output is reused when processing resumes.</p>
            <form method="POST" action="{{ route('catalogue.reviews.start', $review->id) }}">
                @csrf
                <button class="btn btn-primary">{{ $review->status === 'awaiting_provider' ? 'Start AI review' : 'Resume processing' }}</button>
            </form>
        @else
            <p class="mb-0">No AI review provider is ready. A system owner must configure and enable review processing.
                @can('access-system')<a href="{{ route('catalogue.review-providers.index') }}">Open review provider settings</a>.@endcan
            </p>
        @endif
    </section>
@endif
@if (in_array($review->status, ['awaiting_provider', 'queued', 'waiting', 'paused'], true))
    <form method="POST" action="{{ route('catalogue.reviews.cancel', $review->id) }}" class="mb-4">
        @csrf
        <button class="btn btn-outline-secondary">Cancel review processing</button>
    </form>
@endif
@if ($hasResult)
    <p>Inspect the proposed changes and evidence. AI review provides recommendations; you decide which final question and answer to save.</p>
    @if (! empty($detail['validation_errors']))
        <section class="alert alert-warning">
            <h2 class="h5">Corrections needed before acceptance</h2>
            <ul class="mb-0">
                @foreach (\Illuminate\Support\Arr::flatten($detail['validation_errors']) as $message)
                    @if (is_string($message))<li class="text-break">{{ $message }}</li>@endif
                @endforeach
            </ul>
        </section>
    @endif
@endif
<div class="row g-4 mb-4">
    <div class="{{ $hasResult ? 'col-lg-6' : 'col-12' }}">
        <section class="module-card h-100">
            <h2 class="h4">Original question</h2>
            @include('catalogue.reviews.question-summary', ['question' => $detail['source'] ?? [], 'mediaVersion' => $version, 'useSourceImages' => true])
            <a class="d-inline-block mt-3" href="{{ $sourceUrl }}">{{ $review->catalogue_version_id ? 'Open source catalogue version' : 'Open original imported draft' }}</a>
        </section>
    </div>
    @if ($hasResult)
        <div class="col-lg-6">
            <section class="module-card h-100">
                <h2 class="h4">AI proposal</h2>
                @include('catalogue.reviews.question-summary', ['question' => $detail['proposal'], 'mediaVersion' => $version, 'useSourceImages' => false])
            </section>
        </div>
    @endif
</div>
@if ($hasResult)
    @include('catalogue.reviews.findings')
    <section class="module-card mb-4" aria-labelledby="review-graphic-heading">
        <h2 id="review-graphic-heading" class="h4">Illustration</h2>
        @if (! empty($detail['graphic_brief']) && is_string($detail['graphic_brief']))
            <p class="text-break" style="white-space: pre-wrap">{{ $detail['graphic_brief'] }}</p>
        @else
            <p class="text-secondary">The review did not suggest a specific illustration. You can attach an image while editing the final question.</p>
        @endif
        @if ($graphic['available'] ?? false)
            <img src="{{ route('catalogue.reviews.graphic', $review->id) }}" alt="Generated illustration awaiting your review" class="img-fluid rounded mb-3" style="max-height: 26rem">
            <p class="mb-0">Inspect the illustration for factual accuracy and answer clues. You can choose to attach it when accepting the question.</p>
        @elseif (in_array($graphicStatus, ['queued', 'running', 'waiting', 'processing', 'paused'], true))
            <p class="alert alert-info mb-0">Illustration: {{ $graphicStatus === 'paused' ? 'paused' : ($graphicStatus === 'waiting' ? 'waiting for the provider' : 'being processed') }}.
                @if ($graphicStatus === 'waiting' && $review->graphic_next_attempt_at)Processing can resume from {{ \App\Support\ViewerTime::format($review->graphic_next_attempt_at, \App\Support\ViewerTime::zone(request())) }}.@endif
                <a href="{{ route('catalogue.reviews.show', $review->id) }}">Refresh the result</a> to check its status.
            </p>
            @if ($canResumeGraphic)
                @if ($ready && ! empty($provider['image_model']))
                    <form method="POST" action="{{ route('catalogue.reviews.generate-graphic', $review->id) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="submission_key" value="{{ $review->graphic_submission_key }}">
                        <input type="hidden" name="prompt" value="{{ $review->graphic_prompt }}">
                        <p class="form-text">Resume this illustration request using the same instructions. Any saved provider result is reused.</p>
                        <button class="btn btn-outline-primary">Resume illustration processing</button>
                    </form>
                @else
                    <p class="mt-3 mb-0">Ask a system owner to restore the review provider and image model before resuming the illustration.</p>
                @endif
            @endif
            @if ($review->status === 'complete' && in_array($graphicStatus, ['queued', 'waiting', 'paused'], true))
                <form method="POST" action="{{ route('catalogue.reviews.cancel', $review->id) }}" class="mt-3">
                    @csrf
                    <button class="btn btn-outline-secondary">Cancel illustration processing</button>
                </form>
            @endif
        @elseif ($graphicStatus === 'outcome_unknown')
            <p class="alert alert-warning mb-0">The image provider may have incurred usage. This image request will not be retried automatically; inspect provider usage before requesting a replacement.</p>
        @elseif ($graphicStatus === 'failed')
            <p class="alert alert-warning mb-0">The illustration could not be prepared. {{ $review->graphic_error_message }}</p>
        @elseif ($graphicStatus === 'cancelled')
            <p class="alert alert-secondary mb-0">The illustration request was cancelled. You can upload an image when accepting the question.</p>
        @elseif ($review->status === 'complete' && $graphicStatus === 'none')
            @if ($ready && ! empty($provider['image_model']))
                <form method="POST" action="{{ route('catalogue.reviews.generate-graphic', $review->id) }}">
                    @csrf
                    <input type="hidden" name="submission_key" value="{{ is_string(old('submission_key')) ? old('submission_key') : $graphicSubmissionKey }}">
                    <label for="graphic-prompt" class="form-label">Illustration instructions</label>
                    <textarea id="graphic-prompt" name="prompt" class="form-control" rows="4" maxlength="4000" required>{{ is_string(old('prompt', $detail['graphic_brief'] ?? '')) ? old('prompt', $detail['graphic_brief'] ?? '') : '' }}</textarea>
                    <p class="form-text">Generating one illustration uses the configured image model and can incur API charges. It is not attached until you choose it during acceptance.</p>
                    <button class="btn btn-outline-primary">Generate illustration</button>
                </form>
            @else
                <p class="mb-0">Generated illustrations are not enabled. You can upload an image when accepting the question.
                    @can('access-system')<a href="{{ route('catalogue.review-providers.index') }}">Configure an image model</a>.@endcan
                </p>
            @endif
        @endif
    </section>
    @if ($review->status === 'complete')
        @if ($graphicStatus === 'running')
            <p class="alert alert-info">An illustration call is in progress. You can accept or reject this proposal after it finishes.</p>
        @else
            @if (in_array($graphicStatus, ['queued', 'waiting', 'paused', 'processing'], true))
                <p class="form-text">Accepting the question without an illustration cancels remaining image work.</p>
            @endif
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ route('catalogue.reviews.edit', $review->id) }}" class="btn btn-primary">Review, edit and accept</a>
                <form method="POST" action="{{ route('catalogue.reviews.reject', $review->id) }}">
                    @csrf
                    <button class="btn btn-outline-danger">Reject proposal</button>
                </form>
            </div>
        @endif
    @endif
@endif
@if (in_array($review->status, ['failed', 'cancelled', 'rejected', 'outcome_unknown'], true))
    <a href="{{ route('catalogue.reviews.create', ['target_type' => $review->catalogue_version_id ? 'catalogue_version' : 'import_item', 'target_id' => $review->catalogue_version_id ?? $review->import_item_id]) }}" class="btn btn-outline-primary mt-3">Request another review</a>
@endif
@endsection
