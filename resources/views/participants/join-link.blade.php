@php($shareId = $shareId ?? 'event-join-link')
<div class="join-share" data-share-url="{{ $shareUrl ?? '' }}" data-share-title="{{ $shareTitle ?? 'Join this trivia event' }}">
    <h3 class="h5" data-share-title>{{ $shareTitle ?? 'Join this trivia event' }}</h3>
    @isset($shareDescription)<p class="text-secondary">{{ $shareDescription }}</p>@endisset
    <label for="{{ $shareId }}" class="form-label">Join link</label>
    <input id="{{ $shareId }}" type="url" class="form-control font-monospace small" readonly value="{{ $shareUrl ?? '' }}" data-share-input>
    <p class="join-share-print-url text-break" data-share-print-url>{{ $shareUrl ?? '' }}</p>
    <div class="d-flex flex-wrap gap-2 mt-3" data-share-tools hidden>
        <button type="button" class="btn btn-outline-primary btn-sm" data-share-copy>Copy link</button>
        <button type="button" class="btn btn-outline-primary btn-sm" data-share-download>Download QR code</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-share-print>Print join card</button>
    </div>
    <p class="small mt-2 mb-0" data-share-feedback role="status" aria-live="polite"></p>
    <div class="join-qr mt-3" data-share-qr></div>
    <p class="small text-secondary mt-2 mb-0" data-share-qr-caption hidden>Scan with your phone’s camera to open the join link.</p>
</div>
