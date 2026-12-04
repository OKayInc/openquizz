@extends('layouts.account')
@section('title', 'Audience preview · '.$eventName)
@section('content')
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <a href="{{ $reviewUrl }}">Back to publication review</a>
    <span class="text-secondary small">Host-only preview · no live game</span>
</div>
<h1 class="h4 mb-3">{{ $eventName }}</h1>
@if ($preview === null)
    <div class="alert alert-info">Add a question to see the audience preview.</div>
@else
    <section class="module-card p-3 p-lg-5">
        <div class="d-flex justify-content-between flex-wrap gap-2 text-secondary mb-4">
            <span>Question {{ $number }} of {{ $total }}</span>
            <span>{{ $preview['time_limit_seconds'] }} seconds</span>
        </div>
        <h2 class="display-5 text-break text-center mb-4" style="white-space: pre-wrap">{{ $preview['prompt'] }}</h2>
        @if ($preview['images'] !== [])
            <div class="row justify-content-center g-3 mb-4">
                @foreach ($preview['images'] as $image)
                    <div class="{{ count($preview['images']) === 1 ? 'col-12' : 'col-sm-6' }} text-center">
                        <img src="{{ $image['url'] }}" class="img-fluid rounded object-fit-contain" style="max-height: 360px" alt="Question image {{ $loop->iteration }}">
                    </div>
                @endforeach
            </div>
        @endif
        @if ($preview['answer_type'] === 'multiple_choice')
            <div class="row g-3">
                @foreach ($preview['options'] as $option)
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <div class="d-flex gap-3 align-items-start">
                                <span class="fs-4 fw-bold">{{ chr(65 + $loop->index) }}.</span>
                                <div class="flex-grow-1">
                                    @if ($option['image_url'] !== null)
                                        <img src="{{ $option['image_url'] }}" class="img-fluid rounded mb-2 object-fit-contain" style="max-height: 240px" alt="Option {{ chr(65 + $loop->index) }} image">
                                    @endif
                                    @if ($option['label'] !== null)
                                        <div class="fs-4 text-break" style="white-space: pre-wrap">{{ $option['label'] }}</div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-center fs-4 text-secondary mb-0">{{ match ($preview['answer_type']) {
                'number' => 'Answer with a number',
                'date' => 'Answer with a date',
                default => 'Answer with a word or phrase',
            } }}</p>
        @endif
    </section>
    <nav class="d-flex justify-content-between align-items-center gap-2 mt-4" aria-label="Preview navigation">
        @if ($previousUrl)
            <a class="btn btn-outline-primary" href="{{ $previousUrl }}">Previous question</a>
        @else
            <span class="btn btn-outline-secondary disabled" aria-disabled="true">Previous question</span>
        @endif
        <span>{{ $number }} / {{ $total }}</span>
        @if ($nextUrl)
            <a class="btn btn-outline-primary" href="{{ $nextUrl }}">Next question</a>
        @else
            <span class="btn btn-outline-secondary disabled" aria-disabled="true">Next question</span>
        @endif
    </nav>
@endif
@endsection
