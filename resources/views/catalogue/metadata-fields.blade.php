<section class="module-card mb-4">
    <h2 class="h4">Classification and audience</h2>
    <div class="row g-3">
        @foreach (['category' => ['Category', 120, 'Science'], 'subcategory' => ['Subcategory', 120, 'Astronomy'], 'tags' => ['Tags, separated by commas', 255, 'Canada, Grade 6, space']] as $name => [$label, $limit, $example])
            <div class="{{ $name === 'tags' ? 'col-12' : 'col-md-6' }}">
                <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                <input id="{{ $name }}" name="{{ $name }}" class="form-control" maxlength="{{ $limit }}" placeholder="{{ $example }}" value="{{ $field($name) }}">
            </div>
        @endforeach
        <div class="col-md-6">
            <label for="difficulty" class="form-label">Author difficulty estimate</label>
            <select id="difficulty" name="difficulty" class="form-select">
                <option value="">Unrated</option>
                @foreach (['easy', 'medium', 'hard'] as $level)
                    <option value="{{ $level }}" @selected($field('difficulty') === $level)>{{ ucfirst($level) }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label for="language" class="form-label">Language code</label>
            <input id="language" name="language" class="form-control" maxlength="35" list="catalogue-languages" placeholder="en, fr, es or en-CA" value="{{ $field('language') }}">
            <datalist id="catalogue-languages">
                <option value="en">English</option>
                <option value="fr">French</option>
                <option value="es">Spanish</option>
                <option value="en-CA">Canadian English</option>
                <option value="fr-CA">Canadian French</option>
            </datalist>
        </div>
        @foreach (['audience' => ['Intended audience', 255, 'Families, adults, secondary students'], 'education_level' => ['Educational level', 120, 'Grade 6'], 'country' => ['Country code', 2, 'CA'], 'geographic_relevance' => ['Geographical relevance', 255, 'Ontario, Canada']] as $name => [$label, $limit, $example])
            <div class="col-md-6">
                <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                <input id="{{ $name }}" name="{{ $name }}" class="form-control" maxlength="{{ $limit }}" placeholder="{{ $example }}" value="{{ $field($name) }}">
            </div>
        @endforeach
    </div>
    <div class="mt-4" data-translation-picker data-search-url="{{ route('catalogue.translations') }}" data-exclude-item="{{ $version?->catalogue_item_id }}">
        <h3 class="h6">Related translation</h3>
        <input type="hidden" name="translation_of_id" value="{{ $translation?->catalogue_item_id ?? '' }}" data-translation-id>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="text-break" data-translation-label>{{ $translation ? Str::limit($translation->prompt, 140).' · '.($translation->language ?? 'Language unspecified') : 'No related translation selected.' }}</span>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-translation-clear hidden>Remove link</button>
        </div>
        <div data-translation-search-controls hidden>
            <label for="translation-search" class="form-label">Find another question in your catalogue</label>
            <div class="d-flex gap-2">
                <input id="translation-search" type="search" class="form-control" maxlength="120" data-translation-query autocomplete="off">
                <button type="button" class="btn btn-outline-secondary" data-translation-search>Search</button>
            </div>
            <p class="small text-secondary mt-2 mb-0" role="status" aria-live="polite" data-translation-status></p>
            <ul class="list-group mt-2" data-translation-results></ul>
            <button type="button" class="btn btn-outline-secondary btn-sm mt-2" data-translation-more hidden>Load more</button>
        </div>
        <p class="form-text mb-0">Link versions written in different languages. Each question keeps its own answer key and gameplay statistics.</p>
        <noscript><p class="form-text">To link a new translation, open the original question’s preview and choose Create translation.</p></noscript>
    </div>
</section>

<section class="module-card mb-4">
    <h2 class="h4">Sources and sharing</h2>
    <div class="row g-3">
        <div class="col-md-6">
            <label for="source" class="form-label">Source or attribution</label>
            <input id="source" name="source" class="form-control" maxlength="500" value="{{ $field('source') }}">
        </div>
        <div class="col-md-6">
            <label for="licence" class="form-label">Licence or terms of reuse</label>
            <input id="licence" name="licence" class="form-control" maxlength="255" value="{{ $field('licence') }}">
        </div>
        <div class="col-12">
            <label for="supporting-references" class="form-label">Supporting factual references</label>
            <textarea id="supporting-references" name="supporting_references" class="form-control" maxlength="10000" rows="3" placeholder="One reference or URL per line">{{ $field('supporting_references') }}</textarea>
        </div>
        <div class="col-md-6">
            <label for="copyright" class="form-label">Copyright and image attribution</label>
            <textarea id="copyright" name="copyright" class="form-control" maxlength="500" rows="2">{{ $field('copyright') }}</textarea>
        </div>
        <div class="col-md-6">
            <label for="access" class="form-label">Access if published globally</label>
            <select id="access" name="access" class="form-select">
                <option value="free" @selected($field('access', $version?->access ?? 'free') === 'free')>Free</option>
                <option value="paid" @selected($field('access') === 'paid')>Paid</option>
            </select>
            <p class="form-text mb-0">Paid questions can be classified now. Purchasing and paid imports are not yet available.</p>
        </div>
    </div>
    <p class="form-text mb-0 mt-3">Every save creates a private version. Global sharing requires a source and licence covering the question and its images, followed by publication approval.</p>
</section>

<section class="module-card mb-4">
    <h2 class="h4">Validity and review dates</h2>
    <p class="form-text">These dates help you maintain time-sensitive questions. They are reminders for catalogue management.</p>
    <div class="row g-3">
        @foreach (['valid_from' => 'Valid from', 'valid_until' => 'Valid until', 'review_on' => 'Review on'] as $name => $label)
            <div class="col-md-4">
                <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                <input id="{{ $name }}" name="{{ $name }}" type="date" class="form-control" value="{{ $field($name) }}">
            </div>
        @endforeach
    </div>
</section>
