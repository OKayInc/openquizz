@extends('layouts.account')
@section('title', 'MCP application registered')
@section('content')
<h1 class="h2 mb-3">Application registered: {{ $client->name }}</h1>
<div class="module-card">
    <p>Copy these values into the application's OAuth connection settings. The client secret is displayed once.</p>
    <label for="mcp-url" class="form-label">MCP server URL</label>
    <input id="mcp-url" class="form-control mb-3" value="{{ $resource }}" readonly>
    <label for="mcp-id" class="form-label">OAuth client ID</label>
    <input id="mcp-id" class="form-control mb-3 font-monospace" value="{{ $client->id }}" readonly>
    <label for="mcp-secret" class="form-label">OAuth client secret</label>
    <textarea id="mcp-secret" class="form-control mb-3 font-monospace" rows="3" readonly autocomplete="off" spellcheck="false">{{ $secret }}</textarea>
    <p>Use OAuth authorization code with PKCE S256. Keep the client secret in the application's secure settings. Each user must authorize their own account.</p>
    <a class="btn btn-primary" href="{{ route('system.mcp-clients.index') }}">Back to applications</a>
</div>
@endsection
