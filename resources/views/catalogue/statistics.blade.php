<section class="module-card p-3 p-md-4 mb-4" aria-labelledby="version-stats">
    <h2 id="version-stats">Performance of this version</h2>
    <p>Automatic difficulty <strong>{{ ucfirst($statistics['automatic'] ?? 'unrated') }}</strong>
        @if ($version->difficulty) · Host rating <strong>{{ ucfirst($version->difficulty) }}</strong> @endif
    </p>
    <details class="small mb-3">
        <summary>How the rating works</summary>
        <p class="mt-2 mb-0">The estimate needs 10 judged attempts. It divides correct answers by judged attempts plus missed opportunities in regular direct rounds that score everyone. Below 40% is hard. At least 70% is easy if correct direct answers take at most 75% of the clock on average, or if there are no direct timings. Other results are medium. A host rating takes priority.</p>
    </details>
    @if (! $statistics['appearances'])
        <p class="mb-0">No completed game has revealed this version yet.</p>
    @else
        <div class="row g-2 mb-3">
            @foreach (['appearances' => 'Appearances', 'exposures' => 'Opportunities', 'submissions' => 'Answers given', 'judged' => 'Judged attempts'] as $key => $label)
                <div class="col-6 col-md-3"><dl class="lobby-stat p-2 p-sm-3 h-100 mb-0"><dt class="small text-break">{{ $label }}</dt><dd class="h4">{{ number_format($statistics[$key]) }}</dd></dl></div>
            @endforeach
        </div>
        <p>
            @foreach (['correct' => 'accuracy', 'wrong' => 'wrong_percent', 'unanswered' => 'unanswered_percent'] as $key => $percent)
                <strong>{{ number_format($statistics[$key]) }}</strong> {{ $key }}
                @if ($statistics[$percent] !== null) ({{ $statistics[$percent] }}%) @endif ·
            @endforeach
            <strong>{{ number_format($statistics['skipped']) }}</strong> skipped
        </p>
        <p class="small text-secondary">Correct and wrong percentages use judged attempts. Unanswered means no attempt by an eligible player or team. Skipped entries earned no verdict after a scoring cutoff.</p>
        @include('statistics.times', ['times' => $statistics['times']])
    @endif
</section>
