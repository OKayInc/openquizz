@php
    $classification = \App\Domain\Questions\QuestionClassification::values($classificationSource ?? null);
    $educationChoices = \App\Domain\Questions\QuestionClassificationOptions::educationLevels();
    $countryChoices = \App\Domain\Questions\QuestionClassificationOptions::countries();
    $audienceSuggestions = \App\Domain\Questions\QuestionClassificationOptions::audienceSuggestions();
    $selectedEducation = old('education_level', $classification['education_level']);
    $selectedCountry = old('country', $classification['country']);
    $selectedAudience = old('audience_tags', $classification['audience_tags']);
    $selectedAudience = is_array($selectedAudience) ? $selectedAudience : [];
    $audienceChoices = [];
    $selectedAudienceKeys = [];
    foreach ($selectedAudience as $tag) {
        if (! is_string($tag)) {
            continue;
        }
        $tag = trim(preg_replace('/\s+/u', ' ', $tag) ?? $tag);
        if ($tag === '') {
            continue;
        }
        $key = mb_strtolower($tag, 'UTF-8');
        $audienceChoices[$key] ??= $tag;
        $selectedAudienceKeys[$key] = true;
    }
    foreach ($audienceSuggestions as $tag) {
        $audienceChoices[mb_strtolower($tag, 'UTF-8')] ??= $tag;
    }
@endphp
<div class="col-md-6">
    <label for="education-level" class="form-label">Maximum education level</label>
    <select id="education-level" name="education_level" class="form-select" aria-describedby="education-level-help">
        <option value="" @selected($selectedEducation === null || $selectedEducation === '')>Not specified</option>
        @if ($classification['education_level'] !== null && ! array_key_exists($classification['education_level'], $educationChoices))
            <option value="{{ $classification['education_level'] }}" @selected($selectedEducation === $classification['education_level'])>{{ $classification['education_level'] }} (existing value)</option>
        @endif
        @foreach ($educationChoices as $value => $label)
            <option value="{{ $value }}" @selected($selectedEducation === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <p id="education-level-help" class="form-text mb-0">The highest education level this question is intended for. This does not restrict who can play.</p>
</div>
<div class="col-md-6">
    <label for="country" class="form-label">Country</label>
    <select id="country" name="country" class="form-select">
        <option value="" @selected($selectedCountry === null || $selectedCountry === '')>Not specified</option>
        @if ($classification['country'] !== null && ! array_key_exists($classification['country'], $countryChoices))
            <option value="{{ $classification['country'] }}" @selected($selectedCountry === $classification['country'])>{{ $classification['country'] }} (existing value)</option>
        @endif
        @foreach ($countryChoices as $code => $label)
            <option value="{{ $code }}" @selected($selectedCountry === $code)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div class="col-12" data-audience-tags data-max-tags="{{ \App\Domain\Questions\QuestionClassification::MAX_AUDIENCE_TAGS }}" data-max-tag-length="{{ \App\Domain\Questions\QuestionClassification::MAX_AUDIENCE_TAG_LENGTH }}">
    <label for="audience-tags" class="form-label" data-audience-label>Intended audience</label>
    <input type="hidden" name="audience_tags[]" value="">
    <select id="audience-tags" name="audience_tags[]" class="form-select" multiple size="6" aria-describedby="audience-tags-help" data-audience-select>
        @foreach ($audienceChoices as $key => $tag)
            <option value="{{ $tag }}" @selected(isset($selectedAudienceKeys[$key]))>{{ $tag }}</option>
        @endforeach
    </select>
    <div data-audience-enhanced hidden>
        <ul class="d-flex flex-wrap gap-2 list-unstyled mb-2" aria-label="Selected audience tags" data-audience-chips></ul>
        <div class="d-flex flex-wrap flex-sm-nowrap gap-2">
            <input id="audience-tag-input" type="text" class="form-control" list="audience-tag-suggestions" autocomplete="off" placeholder="Choose or type a tag" aria-describedby="audience-tags-help audience-tags-status" data-audience-input>
            <button type="button" class="btn btn-outline-secondary text-nowrap" data-audience-add>Add tag</button>
        </div>
    </div>
    <datalist id="audience-tag-suggestions">
        @foreach ($audienceSuggestions as $tag)
            <option value="{{ $tag }}"></option>
        @endforeach
    </datalist>
    <p id="audience-tags-help" class="form-text mb-0" data-audience-help>Choose one or more audience tags. Hold Ctrl (Command on Mac) to select or deselect several tags. Leave the selection empty for no audience classification.</p>
    <p id="audience-tags-status" class="form-text mb-0" role="status" aria-live="polite" data-audience-status></p>
</div>
