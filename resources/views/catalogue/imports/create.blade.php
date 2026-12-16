@extends('layouts.account')
@section('title', 'Start a question import')
@section('content')
<a href="{{ route('catalogue.imports.index') }}">Back to imports</a>
<h1 class="h2 my-4">Start a question import</h1>
@include('catalogue.imports.navigation')
<p>Questions enter a private review area first. File imports can be added to your catalogue after validation and your review. Open Trivia Database imports also require AI review.</p>
@if ($playing)
    <p class="alert alert-info">New imports are unavailable while you are registered in a live or paused game.</p>
@endif
<div class="row g-4">
    <div class="col-lg-6">
        <section class="module-card h-100">
            <h2 class="h4">Upload a question file</h2>
            <p>Choose an available file format and start with its template so questions and answers use the expected fields.</p>
            <div class="d-flex flex-wrap gap-2 mb-3">
                @foreach ($fileProviders as $provider)
                    <a class="btn btn-outline-secondary btn-sm" href="{{ route('catalogue.imports.templates', $provider['id']) }}">{{ $provider['name'] }} template</a>
                @endforeach
            </div>
            @php($enabledFiles = array_filter($fileProviders, fn ($provider) => $provider['enabled']))
            @if ($enabledFiles === [])
                <p class="alert alert-secondary">File imports are disabled. A system owner can enable a file provider in Manage providers.</p>
            @endif
            <form method="POST" action="{{ route('catalogue.imports.store-file') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="import_source" value="file">
                <input type="hidden" name="submission_key" value="{{ old('import_source') === 'file' ? old('submission_key', $fileSubmissionKey) : $fileSubmissionKey }}">
                <fieldset @disabled($playing || $enabledFiles === [])>
                    <legend class="visually-hidden">File import settings</legend>
                    <div class="mb-3">
                        <label class="form-label" for="file-provider">File format</label>
                        <select class="form-select" id="file-provider" name="provider_id" required aria-describedby="file-limits">
                            <option value="">Choose a format</option>
                            @foreach ($fileProviders as $provider)
                                <option value="{{ $provider['id'] }}" @selected(old('provider_id') === $provider['id']) @disabled(! $provider['enabled'])>{{ $provider['name'] }}{{ $provider['enabled'] ? '' : ' — disabled' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="import-file">Question file</label>
                        <input class="form-control" id="import-file" type="file" name="file" accept="{{ $fileExtensions }}" required aria-describedby="file-limits">
                        <div class="form-text" id="file-limits">
                            @foreach ($enabledFiles as $provider)
                                <span class="d-block">{{ $provider['name'] }}: up to {{ $provider['max_batch_size'] }} rows and {{ $provider['config']['max_file_kib'] ?? 2048 }} KiB.</span>
                            @endforeach
                            Legacy .xls files are not supported. Save the workbook as .xlsx first.
                        </div>
                        @if ($errors->any() && old('import_source') === 'file')
                            <p class="form-text">Choose your file again before retrying. The submission identifier is preserved to prevent a duplicate import.</p>
                        @endif
                    </div>
                    <button class="btn btn-primary">Upload for review</button>
                </fieldset>
            </form>
            <details class="mt-4">
                <summary>What can I include?</summary>
                <p class="small mt-2">Provide question text, the answer type, answer choices or an exact answer, and any known category, tags, source, licence, audience, country, or maximum education level. Leave unknown details blank. The template includes an example and the supported columns.</p>
                <p class="small mb-0">These imports contain text only. You can add graphics and refine a question in the catalogue editor after accepting it. Global publication still needs a separate review.</p>
            </details>
        </section>
    </div>
    <div class="col-lg-6">
        <section class="module-card h-100">
            <h2 class="h4">Open Trivia Database</h2>
            @php($remote = $providers['opentdb'] ?? null)
            <p>Fetch multiple-choice or true/false questions with their original answers, category, difficulty estimate, and reuse terms.</p>
            <p class="alert alert-info">These imports start as <strong>Awaiting AI review</strong>. Request a review for each draft, inspect the proposed improvements, and accept the final question into your private catalogue. Original sources and reuse terms are preserved.</p>
            @if (! ($remote['enabled'] ?? false))
                <p class="alert alert-secondary">Open Trivia Database imports are disabled. A system owner can enable this provider in Manage providers.</p>
            @endif
            <form method="POST" action="{{ route('catalogue.imports.store-opentdb') }}">
                @csrf
                <input type="hidden" name="import_source" value="opentdb">
                <input type="hidden" name="submission_key" value="{{ old('import_source') === 'opentdb' ? old('submission_key', $remoteSubmissionKey) : $remoteSubmissionKey }}">
                <fieldset @disabled($playing || ! ($remote['enabled'] ?? false))>
                    <legend class="visually-hidden">Open Trivia Database import settings</legend>
                    <div class="mb-3">
                        <label class="form-label" for="remote-amount">Number of questions</label>
                        <input class="form-control" type="number" name="amount" id="remote-amount" min="1" max="{{ $remote['max_batch_size'] ?? 500 }}" value="{{ old('amount', min(25, $remote['max_batch_size'] ?? 500)) }}" required aria-describedby="remote-limits">
                        <div class="form-text" id="remote-limits">Up to {{ $remote['max_batch_size'] ?? 500 }} questions per import. Larger imports run in smaller groups and respect the provider’s request limits.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="remote-category">Source category</label>
                        <select class="form-select" name="category" id="remote-category">
                            <option value="">Any category</option>
                            @foreach ($categories as $value => $label)
                                <option value="{{ $value }}" @selected((string) old('category') === (string) $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="remote-difficulty">Source difficulty</label>
                            <select class="form-select" name="difficulty" id="remote-difficulty">
                                <option value="">Any difficulty</option>
                                @foreach (['easy', 'medium', 'hard'] as $difficulty)
                                    <option value="{{ $difficulty }}" @selected(old('difficulty') === $difficulty)>{{ ucfirst($difficulty) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="remote-type">Question type</label>
                            <select class="form-select" name="type" id="remote-type">
                                <option value="">Any type</option>
                                <option value="multiple" @selected(old('type') === 'multiple')>Multiple choice</option>
                                <option value="boolean" @selected(old('type') === 'boolean')>True / false</option>
                            </select>
                        </div>
                    </div>
                    <button class="btn btn-primary">Fetch for later AI review</button>
                </fieldset>
            </form>
            <p class="small text-secondary mt-3 mb-0">Source difficulty and category are provisional. AI suggestions and human review will help assess accuracy, wording, question type, classification, graphics, points, and answering time.</p>
        </section>
    </div>
</div>
@endsection
