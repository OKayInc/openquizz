@extends('layouts.account')
@section('title', 'MCP applications')
@section('content')
<h1 class="h2 mb-3">MCP applications</h1>
<p>Register a trusted OAuth application before connecting ChatGPT or another MCP client. Each person signs in to OpenQuizz and approves their own permissions.</p>
<div class="module-card mb-4">
    <h2 class="h4">Register an application</h2>
    <p>MCP server URL: <code>{{ $resource }}</code>. Use OAuth with a pre-registered client. Copy the exact callback URL shown by ChatGPT into the field below.</p>
    <form method="POST" action="{{ route('system.mcp-clients.store') }}">
        @csrf
        <input type="hidden" name="submission_id" value="{{ old('submission_id', $submissionId) }}">
        <label for="mcp-client-name" class="form-label">Application name</label>
        <input id="mcp-client-name" name="name" class="form-control mb-3" value="{{ old('name') }}" maxlength="80" required>
        <label for="mcp-redirects" class="form-label">Allowed callback URLs</label>
        <textarea id="mcp-redirects" name="redirect_uris" class="form-control mb-1" rows="3" maxlength="10000" required>{{ old('redirect_uris') }}</textarea>
        <p class="small text-secondary">One exact HTTPS URL per line, up to five. Wildcards are not supported.</p>
        <fieldset class="mb-3">
            <legend class="h6">Maximum permissions the application may request</legend>
            @foreach ($scopeLabels as $scope => $label)
                <div class="form-check mb-2">
                    <input id="mcp-scope-{{ $loop->index }}" name="scopes[]" value="{{ $scope }}" type="checkbox" class="form-check-input" @checked(in_array($scope, is_array(old('scopes')) ? old('scopes') : ['catalogue:read', 'imports:read', 'imports:write', 'reviews:request'], true))>
                    <label class="form-check-label" for="mcp-scope-{{ $loop->index }}">{{ $label }}</label>
                </div>
            @endforeach
        </fieldset>
        <label for="mcp-password" class="form-label">Current password</label>
        <input id="mcp-password" name="current_password" type="password" class="form-control mb-3" autocomplete="current-password" required>
        <button class="btn btn-primary" type="submit">Register application</button>
    </form>
</div>
<div class="module-card">
    <h2 class="h4">Registered applications</h2>
    @forelse ($clients as $client)
        <article class="border-top py-3">
            <h3 class="h5">{{ $client->name }}</h3>
            <p class="mb-1">{{ $client->revoked_at ? 'Revoked' : 'Active' }} · Client ID <code>{{ $client->id }}</code></p>
            <ul>@foreach ($client->redirect_uris as $uri)<li class="text-break">{{ $uri }}</li>@endforeach</ul>
            @if (! $client->revoked_at)
                <form method="POST" action="{{ route('system.mcp-clients.destroy', $client) }}">
                    @csrf @method('DELETE')
                    <button class="btn btn-outline-danger" type="submit">Revoke {{ $client->name }}</button>
                </form>
            @endif
        </article>
    @empty
        <p>No applications registered.</p>
    @endforelse
    {{ $clients->links() }}
</div>
@endsection
