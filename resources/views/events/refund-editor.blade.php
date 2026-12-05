@php
    $base = old('refund_base_percent', $refundForm['base']);
    $rows = session()->hasOldInput() ? old('refund_tiers', []) : $refundForm['tiers'];
    $maxTiers = \App\Domain\Billing\RefundPolicy::MAX_TIERS;
    $rows = is_array($rows) ? array_slice(array_filter($rows, 'is_array'), 0, $maxTiers) : [];
@endphp
<fieldset class="col-12" data-refund-editor data-max-tiers="{{ $maxTiers }}">
    <legend class="h5">Custom refund terms</legend>
    <div class="mb-3">
        <label class="form-label" for="refund_base_percent">Fallback refund (%)</label>
        <input class="form-control" id="refund_base_percent" name="refund_base_percent" type="number"
               min="0" max="100" step="0.01" value="{{ is_scalar($base) ? $base : '' }}">
        <div class="form-text">Refund this percentage of the admission fee paid after the last cutoff. With no cutoffs it applies at all times.</div>
    </div>
    <p>For each cutoff, enter the percentage for deregistrations up to and including that time. Cutoffs use elapsed time from the scheduled start. One day is always 24 hours, including when the clocks change. If more than one cutoff is still ahead, the earliest one applies.</p>
    <div data-refund-rows>
        @foreach ($rows as $row)
            @include('events.refund-tier', ['index' => $loop->index, 'row' => $row])
        @endforeach
    </div>
    <button type="button" class="btn btn-outline-primary" data-add-refund-tier>Add cutoff</button>
    <template data-refund-template>
        @include('events.refund-tier', ['index' => '__INDEX__', 'row' => []])
    </template>
</fieldset>
