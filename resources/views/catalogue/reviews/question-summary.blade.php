@php
    $display = function (mixed $value): string {
        if (is_array($value)) {
            return implode(', ', array_map(fn ($part) => (string) $part, array_filter($value, 'is_scalar')));
        }
        return is_scalar($value) && (string) $value !== '' ? (string) $value : 'Unspecified';
    };
    $answerTypes = ['multiple_choice' => 'Multiple choice', 'text' => 'Exact word or text', 'number' => 'Exact number', 'date' => 'Exact date'];
    $typeValue = $display($question['answer_type'] ?? null);
    $options = is_array($question['options'] ?? null) ? $question['options'] : [];
    $correct = is_numeric($question['correct_option'] ?? null) ? (int) $question['correct_option'] : null;
    $sourceMedia = $mediaVersion?->media ?? collect();
    $promptIds = is_array($question['prompt_image_ids'] ?? null) ? $question['prompt_image_ids'] : [];
    $promptMedia = ($useSourceImages ?? false) ? $sourceMedia->where('kind', 'prompt') : $sourceMedia->where('kind', 'prompt')->whereIn('id', $promptIds);
    $optionMedia = $sourceMedia->where('kind', 'option')->keyBy('id');
@endphp
<h3 class="h5 text-break" style="white-space: pre-wrap">{{ $display($question['prompt'] ?? null) }}</h3>
<p class="small text-secondary">{{ $answerTypes[$typeValue] ?? $typeValue }}</p>
@if ($mediaVersion)
    <div class="d-flex flex-wrap gap-2">
        @foreach ($promptMedia as $image)
            <img src="{{ route('catalogue.media', [$mediaVersion, $image]) }}" alt="Question image {{ $loop->iteration }}" class="img-fluid rounded mb-2" style="max-height: 12rem">
        @endforeach
    </div>
@endif
@if ($options !== [] && $typeValue === 'multiple_choice')
    <ol type="A">
        @foreach ($options as $position => $option)
            @php
                $mediaId = $question['option_media_ids'][$position] ?? null;
                $image = is_string($mediaId) ? $optionMedia->get($mediaId) : null;
                if ($image === null && ($useSourceImages ?? false)) {
                    $image = $sourceMedia->where('kind', 'option')->firstWhere('position', (int) $position + 1);
                }
            @endphp
            <li class="mb-2 text-break">
                @if ($image && $mediaVersion)
                    <img src="{{ route('catalogue.media', [$mediaVersion, $image]) }}" alt="Answer option image" class="img-fluid rounded me-2" style="max-height: 7rem">
                @endif
                {{ $display($option) }}
                @if ((int) $position === $correct)<span class="badge text-bg-success">{{ ($useSourceImages ?? false) ? 'Source answer' : 'Proposed answer' }}</span>@endif
            </li>
        @endforeach
    </ol>
@else
    <p class="text-break"><strong>Answer:</strong> {{ $display($question['exact_answer'] ?? null) }}</p>
    @if (! empty($question['alternative_answers']))
        <p class="text-break"><strong>Also accepted:</strong> {{ $display($question['alternative_answers']) }}</p>
    @endif
@endif
<dl class="row mb-0">
    @foreach ([
        'category' => 'Category', 'subcategory' => 'Subcategory', 'tags' => 'Tags', 'difficulty' => 'Difficulty',
        'audience_tags' => 'Intended audience', 'education_level' => 'Maximum education level', 'country' => 'Country',
        'geographic_relevance' => 'Geographical relevance', 'time_limit_seconds' => 'Answering time (seconds)',
        'recommended_correct_points' => 'Suggested reward points', 'recommended_incorrect_penalty' => 'Suggested penalty',
        'source' => 'Source', 'licence' => 'Reuse terms', 'copyright' => 'Attribution', 'supporting_references' => 'Supporting references',
    ] as $field => $label)
        @if (isset($question[$field]) && $question[$field] !== '' && $question[$field] !== [])
            <dt class="col-sm-5">{{ $label }}</dt>
            <dd class="col-sm-7 text-break" style="white-space: pre-wrap">{{ $display($question[$field]) }}</dd>
        @endif
    @endforeach
</dl>
