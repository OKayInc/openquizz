<fieldset class="row g-2 align-items-end border rounded p-2 mb-3" data-refund-tier>
    <legend class="float-none w-auto small px-1 mb-0">Refund cutoff</legend>
    <label class="col-sm">
        Time
        <input type="number" class="form-control" min="0" step="1" name="refund_tiers[{{ $index }}][amount]"
               value="{{ is_scalar($row['amount'] ?? null) ? $row['amount'] : '' }}" required>
    </label>
    <label class="col-sm">
        Unit
        <select class="form-select" name="refund_tiers[{{ $index }}][unit]">
            @foreach (['minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days'] as $value => $label)
                <option value="{{ $value }}" @selected(($row['unit'] ?? 'hours') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="col-sm">
        Event start
        <select class="form-select" name="refund_tiers[{{ $index }}][direction]">
            <option value="before" @selected(($row['direction'] ?? 'before') === 'before')>Before start</option>
            <option value="after" @selected(($row['direction'] ?? '') === 'after')>After start</option>
        </select>
    </label>
    <label class="col-sm">
        Refund (%)
        <input type="number" class="form-control" min="0" max="100" step="0.01" name="refund_tiers[{{ $index }}][percent]"
               value="{{ is_scalar($row['percent'] ?? null) ? $row['percent'] : '' }}" required>
    </label>
    <div class="col-sm-auto">
        <button class="btn btn-outline-secondary" type="button" data-remove-refund-tier>Remove cutoff</button>
    </div>
</fieldset>
