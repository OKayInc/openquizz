@extends('layouts.account')
@section('title', 'Save to my catalogue')
@section('content')
<a href="{{ route('events.questions.index', $event) }}">Back to question bank</a>
<h1 class="h2 my-4">Save to my catalogue</h1>
<section class="module-card">
    <h2 class="h5 text-break">{{ $question->prompt }}</h2>
    <p>The question, answers and images will be saved privately. To share this version, submit it for review after saving.</p>
    <form method="POST" action="{{ route('catalogue.store', [$event, $question]) }}" class="row g-3">
        @csrf
        <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
        <div class="col-12">
            <label for="previous" class="form-label">Catalogue entry</label>
            <select class="form-select" id="previous" name="previous_id">
                <option value="">Create a new entry</option>
                @foreach ($previous as $prior)
                    <option value="{{ $prior->id }}" @selected(old('previous_id') === $prior->id)>Revise v{{ $prior->revision }} · {{ Str::limit($prior->prompt, 120) }}</option>
                @endforeach
            </select>
            <div class="form-text">A revision keeps earlier versions and existing events intact. Entries awaiting review can be revised after review or withdrawal.</div>
        </div>
        <div class="col-md-6">
            <label for="category" class="form-label">Category</label>
            <input class="form-control" id="category" name="category" maxlength="120" value="{{ old('category', $question->category?->name) }}">
        </div>
        <div class="col-md-6">
            <label for="tags" class="form-label">Tags, separated by commas</label>
            <input class="form-control" id="tags" name="tags" maxlength="255" value="{{ old('tags') }}" placeholder="Canada, Grade 6, geography">
        </div>
        <div class="col-md-6">
            <label for="difficulty" class="form-label">Difficulty</label>
            <select class="form-select" id="difficulty" name="difficulty">
                <option value="">Estimate from results</option>
                @foreach (['easy', 'medium', 'hard'] as $level)
                    <option value="{{ $level }}" @selected(old('difficulty') === $level)>{{ ucfirst($level) }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label for="access" class="form-label">Access if published</label>
            <select id="access" name="access" class="form-select">
                <option value="free">Free</option>
                <option value="paid" @selected(old('access') === 'paid')>Paid · imports unavailable</option>
            </select>
        </div>
        <div class="col-md-6">
            <label for="source" class="form-label">Source or attribution</label>
            <input class="form-control" id="source" name="source" maxlength="500" value="{{ old('source') }}">
        </div>
        <div class="col-md-6">
            <label for="licence" class="form-label">Licence or terms of reuse</label>
            <input class="form-control" id="licence" name="licence" maxlength="255" value="{{ old('licence') }}">
        </div>
        <div class="col-12">
            <p class="form-text">Global submissions require a source and licence covering the question and all images. Check embedded image metadata before sharing.</p>
            <button class="btn btn-primary">Save privately</button>
        </div>
    </form>
</section>
@endsection
