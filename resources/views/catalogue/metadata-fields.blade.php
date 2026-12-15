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
            <label for="language" class="form-label">Original language</label>
            <input id="language" name="language" class="form-control" maxlength="35" list="catalogue-languages" aria-describedby="original-language-help" placeholder="en, fr, es or en-CA" value="{{ $field('language') }}">
            <datalist id="catalogue-languages">
                <option value="en">English</option>
                <option value="fr">French</option>
                <option value="es">Spanish</option>
                <option value="en-CA">Canadian English</option>
                <option value="fr-CA">Canadian French</option>
            </datalist>
            <p id="original-language-help" class="form-text mb-0">Optional. The language in which this question was written. Translation support will be added later.</p>
        </div>
        @foreach (['audience' => ['Intended audience', 255, 'Families, adults, secondary students'], 'education_level' => ['Educational level', 120, 'Grade 6'], 'country' => ['Country code', 2, 'CA'], 'geographic_relevance' => ['Geographical relevance', 255, 'Ontario, Canada']] as $name => [$label, $limit, $example])
            <div class="col-md-6">
                <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                <input id="{{ $name }}" name="{{ $name }}" class="form-control" maxlength="{{ $limit }}" placeholder="{{ $example }}" value="{{ $field($name) }}">
            </div>
        @endforeach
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
