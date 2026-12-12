<section class="module-card p-3 p-md-4 mb-4">
    <h2>{{ $title }}</h2>
    <p class="text-secondary">{{ $hint }}</p>
    <div class="d-md-none">
        @foreach ($rows as $group)
            <div class="border-top py-2">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <strong class="text-break">{{ $group->label }}</strong>
                    <span>{{ $group->accuracy() === null ? '—' : $group->accuracy().'%' }}</span>
                </div>
                @if ($group->accuracy() !== null)
                    <div class="progress my-2" style="height: 5px" aria-hidden="true">
                        <div class="progress-bar bg-success" style="width: {{ $group->accuracy() }}%"></div>
                    </div>
                @endif
                <div class="small">{{ $group->correct }} correct · {{ $group->wrong }} wrong · {{ $group->points }} points</div>
                <div class="small text-secondary">{{ $group->submitted }} submitted · {{ $group->seen }} seen</div>
            </div>
        @endforeach
    </div>
    <div class="table-responsive d-none d-md-block">
        <table class="table align-middle text-end mb-0">
            <thead><tr>
                <th scope="col" class="text-start">{{ $title }}</th>
                <th scope="col">Accuracy</th><th scope="col">Correct</th><th scope="col">Wrong</th>
                <th scope="col">Submitted</th><th scope="col">Seen</th><th scope="col">Points</th>
            </tr></thead>
            <tbody>
                @foreach ($rows as $group)
                    <tr>
                        <th scope="row" class="text-start text-break">{{ $group->label }}</th>
                        <td>
                            @if ($group->accuracy() !== null)
                                {{ $group->accuracy() }}%
                                <div class="progress" style="height: 5px" aria-hidden="true">
                                    <div class="progress-bar bg-success" style="width: {{ $group->accuracy() }}%"></div>
                                </div>
                            @else
                                —
                            @endif
                        </td>
                        <td>{{ $group->correct }}</td><td>{{ $group->wrong }}</td>
                        <td>{{ $group->submitted }}</td><td>{{ $group->seen }}</td><td>{{ $group->points }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
