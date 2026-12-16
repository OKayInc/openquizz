@if (! empty($detail['findings']))
    <section class="module-card mb-4" aria-labelledby="review-findings-heading">
        <h2 id="review-findings-heading" class="h4">Review findings</h2>
        @foreach ($detail['findings'] as $check => $finding)
            @if (is_array($finding))
                @php
                    $findingStatus = is_string($finding['status'] ?? null) ? $finding['status'] : 'uncertain';
                    $findingLabels = ['supported' => 'Supported by the review', 'suggestion' => 'Improvement suggested', 'uncertain' => 'Needs your attention', 'not_applicable' => 'Not applicable'];
                @endphp
                <div class="border-bottom border-secondary-subtle py-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <h3 class="h6 mb-0">{{ $checkLabels[$check] ?? 'Review finding' }}</h3>
                        <span class="badge {{ $findingStatus === 'uncertain' ? 'text-bg-warning' : 'text-bg-secondary' }}">{{ $findingLabels[$findingStatus] ?? 'Needs your attention' }}</span>
                    </div>
                    <p class="mb-0 text-break" style="white-space: pre-wrap">{{ is_string($finding['summary'] ?? null) ? $finding['summary'] : '' }}</p>
                </div>
            @endif
        @endforeach
    </section>
@endif
@if (! empty($detail['uncertainties']))
    <section class="alert alert-warning" aria-labelledby="review-uncertainty-heading">
        <h2 id="review-uncertainty-heading" class="h5">Unresolved questions</h2>
        <ul class="mb-0">
            @foreach ($detail['uncertainties'] as $uncertainty)
                @if (is_string($uncertainty))<li class="text-break">{{ $uncertainty }}</li>@endif
            @endforeach
        </ul>
    </section>
@endif
@if (! empty($detail['evidence']))
    <section class="module-card mb-4" aria-labelledby="review-evidence-heading">
        <h2 id="review-evidence-heading" class="h4">Review evidence</h2>
        <p class="small text-secondary">Inspect the sources and decide whether they support the question and answer.</p>
        <ul class="mb-0">
            @foreach ($detail['evidence'] as $evidence)
                @if (is_array($evidence))
                    @php
                        $url = is_string($evidence['url'] ?? null) ? $evidence['url'] : '';
                        $title = is_string($evidence['title'] ?? null) && trim($evidence['title']) !== '' ? $evidence['title'] : ($url ?: 'Supplied reference material');
                        $linked = filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true);
                        $excerpt = $evidence['claim'] ?? ($evidence['excerpt'] ?? ($evidence['summary'] ?? null));
                        $kind = $evidence['kind'] ?? null;
                        $evidenceLabel = match (true) {
                            $kind === 'web_search' && ($evidence['retrieved'] ?? false) === true => 'Retrieved source',
                            $kind === 'supplied_reference' => 'Supplied reference material',
                            default => 'Suggested reference — not retrieved',
                        };
                    @endphp
                    <li class="mb-3 text-break">
                        <span class="badge text-bg-secondary mb-1">{{ $evidenceLabel }}</span><br>
                        @if ($linked)
                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $title }}</a>
                        @else
                            <span>{{ $title }}</span>
                        @endif
                        @if (is_string($excerpt) && $excerpt !== '')<p class="small mt-1 mb-0" style="white-space: pre-wrap">{{ $excerpt }}</p>@endif
                    </li>
                @endif
            @endforeach
        </ul>
    </section>
@else
    <p class="alert alert-secondary">This result has no source references. Check the factual answer independently before accepting it.</p>
@endif
