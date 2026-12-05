@if ($paidDeregistrations->total() > 0)
    <section id="paid-deregistrations" class="module-card mb-4">
        <h2>Paid deregistrations</h2>
        @if ($paidDeregistrations->isNotEmpty())
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th scope="col">{{ $nameHeading }}</th><th scope="col">Deregistered</th>
                            <th scope="col">Refund rate</th><th scope="col">Refund status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($paidDeregistrations as $entry)
                            <tr>
                                <td>{{ $entry->{$nameRelation}->name }}</td>
                                <td>{{ \App\Support\ViewerTime::format($entry->created_at, $viewerTimezone) }}</td>
                                <td>{{ $entry->refund_basis_points === null ? 'Not specified' : \App\Domain\Billing\RefundPolicy::formatPercentage($entry->refund_basis_points) }}</td>
                                <td>{{ \App\Domain\Billing\RefundPolicy::statusLabel($entry->refund_status) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $paidDeregistrations->links() }}
        @else
            <a href="{{ $paidDeregistrations->url(1) }}">View the first page of paid deregistrations</a>
        @endif
    </section>
@endif
