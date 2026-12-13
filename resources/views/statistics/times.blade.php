@php
    $actions = ['correct' => 'Correct answer', 'wrong' => 'Wrong answer', 'buzz' => 'Buzz'];
    $measures = ['mean' => 'Average', 'median' => 'Median', 'modes' => 'Mode', 'min' => 'Fastest', 'max' => 'Slowest'];
    $formatTime = static function (?array $sample, string $stat, bool $unit = false): string {
        if (! $sample || ($stat === 'modes' && empty($sample['modes']))) {
            return '—';
        }
        $value = $stat === 'modes' ? implode(', ', $sample['modes']) : number_format($sample[$stat] / 1000, 3);
        return $unit ? $value.' s' : $value;
    };
@endphp
<div class="d-md-none">
    @foreach ($actions as $key => $label)
        <div class="d-flex flex-wrap justify-content-between align-items-center border-top pt-2 mb-2">
            <strong>{{ $label }}</strong>
            <span class="small text-secondary">{{ $times[$key]['count'] ?? 0 }} {{ Str::plural('sample', $times[$key]['count'] ?? 0) }}</span>
        </div>
        @if ($times[$key])
            <dl class="row row-cols-2 row-cols-sm-5 small mb-2">
                @foreach ($measures as $stat => $measure)
                    <div class="col">
                        <dt>{{ $measure }}</dt>
                        <dd>{{ $formatTime($times[$key], $stat, true) }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    @endforeach
</div>
<div class="table-responsive d-none d-md-block">
    <table class="table align-middle text-end">
        <caption class="caption-top">Times in seconds</caption>
        <thead><tr>
            <th scope="col" class="text-start">Action</th><th scope="col">Samples</th>
            @foreach ($measures as $measure)<th scope="col">{{ $measure }}</th>@endforeach
        </tr></thead>
        <tbody>
            @foreach ($actions as $key => $label)
                <tr>
                    <th scope="row" class="text-start">{{ $label }}</th>
                    <td>{{ $times[$key]['count'] ?? 0 }}</td>
                    @foreach ($measures as $stat => $measure)
                        <td>{{ $formatTime($times[$key], $stat) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<p class="text-secondary mb-1">The mode shows the most frequent whole-second interval. A dash means no sample or no repeated interval.</p>
<p class="text-secondary mb-0">Direct answers and buzzes start at question opening. Phone answers start at the buzz. Spoken answers start when the host gives the floor. Pauses and turns without a response are excluded from answer times.</p>
