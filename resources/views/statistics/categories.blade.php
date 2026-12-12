@extends('layouts.account')
@section('title', 'Results by category')
@section('content')
<a href="{{ $event ? route('events.show', $event) : route('dashboard') }}">{{ $event ? 'Back to event' : 'Back to dashboard' }}</a>
<p class="eyebrow mt-4 mb-2 text-break">{{ $event?->name ?? 'Platform statistics' }}</p>
<h1 class="h2 mb-3">Results by category</h1>
<p>Each appearance counts one revealed question in a completed game. Each eligible player or team has one opportunity per question.</p>
<section class="module-card">
    @if ($categories->isNotEmpty())
        <div class="table-responsive">
            <table class="table align-middle text-end">
                <caption>Accuracy uses judged attempts. Average times include only submitted or spoken responses.</caption>
                <thead>
                    <tr>
                        <th scope="col" class="text-start">Category</th>
                        @foreach (['Appearances', 'Opportunities', 'Correct', 'Wrong', 'No attempt', 'Skipped', 'Accuracy', 'Avg. correct', 'Avg. wrong'] as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($categories as $row)
                        <tr>
                            <th class="text-start text-break" scope="row">{{ $row['category'] ?? 'Uncategorized' }}</th>
                            @foreach (['appearances', 'exposures', 'correct', 'wrong', 'unanswered', 'skipped'] as $key)
                                <td>{{ number_format($row[$key]) }}</td>
                            @endforeach
                            <td>{{ $row['accuracy'] !== null ? $row['accuracy'].'%' : '—' }}</td>
                            @foreach (['mean_correct', 'mean_wrong'] as $key)
                                <td>{{ $row[$key] !== null ? number_format($row[$key] / 1000, 2).' s' : '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $categories->links() }}
    @else
        <p class="mb-0">No results yet. Results appear after a game with revealed questions is complete.</p>
    @endif
</section>
@endsection
