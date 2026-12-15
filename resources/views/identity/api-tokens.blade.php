@extends('layouts.account')
@section('title', 'Catalogue integrations')
@section('content')
@php
    $timezone = \App\Support\ViewerTime::zone(request());
    $selectedScopes = old('scopes', ['catalogue:read']);
    $selectedScopes = is_array($selectedScopes) ? $selectedScopes : [];
@endphp
<h1 class="h2 mb-3">Catalogue integrations</h1>
<p>Give each trusted integration its own named credential and only the permissions it needs. Every request also checks your current catalogue access. Integration access pauses while you are competing in a live or paused event.</p>
<p>Credentials expire and can be revoked here at any time. Changing or resetting your password, or changing your email address, revokes all credentials.</p>
<p>For ChatGPT and other applications connected through sign-in authorization, <a href="{{ route('account.integrations.index') }}">manage your connected apps</a>.</p>

<section class="module-card mb-4" aria-labelledby="credentials-heading">
    <h2 id="credentials-heading" class="h4">Your credentials</h2>
    @forelse ($tokens as $token)
        <article class="border-top border-secondary-subtle py-3">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                <div>
                    <h3 class="h5">{{ $token->name }}</h3>
                    <p class="mb-1"><strong>{{ $token->revoked_at ? 'Revoked' : ($token->isActive() ? 'Active' : 'Expired') }}</strong> · {{ $token->requests_per_minute }} requests per minute</p>
                    <p class="small mb-1">Expires {{ \App\Support\ViewerTime::format($token->expires_at, $timezone) }}</p>
                    <p class="small mb-1">Last used: {{ $token->last_used_at ? \App\Support\ViewerTime::format($token->last_used_at, $timezone) : 'Never' }}</p>
                    <p class="small text-break mb-0">Permissions: {{ implode(', ', $token->scopes) }}</p>
                </div>
                @if (! $token->revoked_at)
                    <form method="POST" action="{{ route('account.api-tokens.destroy', $token) }}">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-outline-danger" type="submit">Revoke {{ $token->name }}</button>
                    </form>
                @endif
            </div>
        </article>
    @empty
        <p class="mb-0">You have not created any integration credentials.</p>
    @endforelse
    {{ $tokens->withQueryString()->links() }}
</section>

<section class="module-card mb-4" aria-labelledby="create-heading">
    <h2 id="create-heading" class="h4">Create a credential</h2>
    @if ($canIssue)
        <p>Up to 10 credentials can be active at once. The secret is displayed once when you create it.</p>
        <form method="POST" action="{{ route('account.api-tokens.store') }}">
            @csrf
            <input type="hidden" name="submission_id" value="{{ old('submission_id', $submissionId) }}">
            <label for="integration-name" class="form-label">Integration name</label>
            <input id="integration-name" name="name" class="form-control mb-3" value="{{ old('name') }}" maxlength="80" required placeholder="For example: my question editor">
            <fieldset class="mb-3">
                <legend class="h6">Permissions</legend>
                @foreach ($scopeLabels as $scope => $label)
                    <div class="form-check mb-2">
                        <input id="scope-{{ $loop->index }}" class="form-check-input" type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, $selectedScopes, true))>
                        <label class="form-check-label" for="scope-{{ $loop->index }}">{{ $label }} <span class="small text-secondary">({{ $scope }})</span></label>
                    </div>
                @endforeach
            </fieldset>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label for="expires-in-days" class="form-label">Expires in days</label>
                    <input id="expires-in-days" name="expires_in_days" type="number" class="form-control" min="1" max="365" value="{{ old('expires_in_days', 90) }}" required>
                </div>
                <div class="col-md-6">
                    <label for="requests-per-minute" class="form-label">Requests per minute</label>
                    <input id="requests-per-minute" name="requests_per_minute" type="number" class="form-control" min="1" max="120" value="{{ old('requests_per_minute', $defaultLimit) }}" required>
                </div>
            </div>
            <p class="small text-secondary">Shared account and network limits also apply.</p>
            <label for="credential-password" class="form-label">Current password</label>
            <input id="credential-password" name="current_password" type="password" class="form-control mb-3" required autocomplete="current-password">
            <button class="btn btn-primary" type="submit">Create credential</button>
        </form>
    @else
        <p class="mb-0">Catalogue author access is required to create a credential. You can still revoke your existing credentials and review their activity.</p>
    @endif
</section>

<section class="module-card" aria-labelledby="activity-heading">
    <h2 id="activity-heading" class="h4">Integration activity</h2>
    <p class="small text-secondary">Activity records the credential, endpoint, time and result. It excludes question content, answers and credential secrets.</p>
    @if ($activities->isEmpty())
        <p class="mb-0">No authenticated integration requests have been recorded.</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th scope="col">Time</th><th scope="col">Credential</th><th scope="col">Request</th><th scope="col">Result</th></tr></thead>
                <tbody>
                @foreach ($activities as $activity)
                    <tr>
                        <td>{{ \App\Support\ViewerTime::format($activity->created_at, $timezone, true) }}</td>
                        <td>{{ $activity->token?->name ?? 'Removed credential' }}</td>
                        <td class="text-break">{{ $activity->method }} {{ $activity->route_pattern }}<br><span class="small text-secondary">Request {{ $activity->request_id }}</span></td>
                        <td>{{ $activity->status }}<br><span class="small text-secondary">{{ $activity->duration_ms }} ms</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $activities->withQueryString()->links() }}
    @endif
</section>
@endsection
