@extends('layouts.account')
@section('title', 'Integration credential created')
@section('content')
<h1 class="h2 mb-3">Credential created: {{ $token->name }}</h1>
<div class="module-card">
    <p>Copy this secret into your integration's secure credential settings now. It will not be displayed again.</p>
    <label for="integration-secret" class="form-label">Bearer credential</label>
    <textarea id="integration-secret" class="form-control font-monospace mb-3" rows="3" readonly spellcheck="false" autocomplete="off">{{ $plainTextToken }}</textarea>
    <p>Use this value in the <code>Authorization: Bearer</code> request header. Keep it out of URLs, public repositories and chat messages.</p>
    <p>Permissions: {{ implode(', ', $token->scopes) }}</p>
    <p>Expires {{ \App\Support\ViewerTime::format($token->expires_at, \App\Support\ViewerTime::zone(request())) }}.</p>
    <a href="{{ route('account.api-tokens.index') }}" class="btn btn-primary">Back to integrations</a>
</div>
@endsection
