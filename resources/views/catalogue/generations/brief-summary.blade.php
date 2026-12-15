@php
    $typeLabels = ['multiple_choice' => 'Multiple choice', 'text' => 'Exact word or text', 'number' => 'Exact number', 'date' => 'Exact date'];
    $countries = \App\Domain\Questions\QuestionClassificationOptions::countries();
@endphp
<p class="text-break" style="white-space: pre-wrap">{{ $brief['topic'] ?? '' }}</p>
<dl class="row mb-0">
    <dt class="col-sm-4">Questions per run</dt><dd class="col-sm-8">{{ $brief['amount'] ?? 'Not specified' }}</dd>
    <dt class="col-sm-4">Question types</dt><dd class="col-sm-8">{{ implode(', ', array_map(fn ($type) => $typeLabels[$type] ?? $type, $brief['answer_types'] ?? [])) }}</dd>
    <dt class="col-sm-4">Maximum output tokens</dt><dd class="col-sm-8">{{ isset($brief['max_output_tokens']) ? number_format($brief['max_output_tokens']) : 'Provider default' }}</dd>
    @foreach (['category' => 'Category', 'subcategory' => 'Subcategory', 'language' => 'Original language', 'difficulty' => 'Requested difficulty', 'education_level' => 'Maximum education level', 'geographic_relevance' => 'Geographical relevance'] as $field => $label)
        <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8 text-break">{{ $brief[$field] ?? 'Not specified' }}</dd>
    @endforeach
    <dt class="col-sm-4">Country</dt><dd class="col-sm-8">{{ $countries[$brief['country'] ?? ''] ?? ($brief['country'] ?? 'Not specified') }}</dd>
    <dt class="col-sm-4">Intended audience</dt><dd class="col-sm-8 text-break">{{ ($brief['audience_tags'] ?? []) === [] ? 'Not specified' : implode(', ', $brief['audience_tags']) }}</dd>
    <dt class="col-sm-4">Graphics</dt><dd class="col-sm-8">{{ ($brief['graphics'] ?? 'none') === 'suggest' ? 'Suggest useful graphics for review' : 'No graphics suggestions' }}</dd>
</dl>
@if (! empty($brief['reference_text']))
    <details class="mt-3">
        <summary>Supplied reference text</summary>
        <div class="text-break mt-2" style="white-space: pre-wrap">{{ $brief['reference_text'] }}</div>
    </details>
@endif
