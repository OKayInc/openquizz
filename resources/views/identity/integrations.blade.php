@extends('layouts.account')
@section('title', 'Connected applications')
@section('content')
<h1 class="h2 mb-3">Connected applications</h1>
<p>These applications use your account's approved catalogue permissions. Changing or resetting your password, or changing your email, revokes every connection.</p>
<p><a href="{{ route('account.api-tokens.index') }}">Manage bearer credentials and integration activity</a></p>
<div class="module-card">
    @forelse ($grants as $grant)
        <article class="border-bottom py-3">
            <h2 class="h5">{{ $grant->client?->name ?? 'Removed application' }}</h2>
            <p>{{ $grant->isActive() ? 'Active' : ($grant->revoked_at || $grant->client?->revoked_at ? 'Revoked' : 'Expired') }} · Expires {{ \App\Support\ViewerTime::format($grant->expires_at, \App\Support\ViewerTime::zone(request())) }}</p>
            <ul>@foreach ($grant->scopes as $scope)<li>{{ $scopeLabels[$scope] ?? $scope }}</li>@endforeach</ul>
            @if (! $grant->revoked_at)
                <form method="POST" action="{{ route('account.integrations.destroy', $grant) }}">
                    @csrf @method('DELETE')
                    <button class="btn btn-outline-danger" type="submit">Revoke connection</button>
                </form>
            @endif
        </article>
    @empty
        <p class="mb-0">No applications connected.</p>
    @endforelse
    {{ $grants->links() }}
</div>
@endsection
