@extends('layouts.account')
@section('title', 'Connect to the catalogue')
@section('content')
<h1 class="h2 mb-3">Connect {{ $client->name }}?</h1>
<div class="module-card">
    <p>This application is requesting access to your OpenQuizz catalogue account.</p>
    <ul>
        @foreach ($scopes as $scope)
            <li>{{ $scopeLabels[$scope] }} <span class="small text-secondary">({{ $scope }})</span></li>
        @endforeach
    </ul>
    @if (in_array('generation:write', $scopes, true))
        <p><strong>Generation can spend your configured AI allowance.</strong> Your provider and budget settings still apply.</p>
    @endif
    @if (in_array('reviews:write', $scopes, true))
        <p><strong>AI review and illustration generation can spend your configured AI allowance.</strong> Your review provider and usage limits still apply. Accepting changes and publishing questions remain human decisions.</p>
    @endif
    <p>Access lasts up to 30 days. You can revoke the connection in your account at any time. Your current permissions and the live-game restrictions apply to every request. Global publication still requires human review.</p>
    <form method="POST" action="{{ route('catalogue.oauth.consent') }}" class="d-flex gap-2">
        @csrf
        <input type="hidden" name="intent" value="{{ $intent }}">
        <button class="btn btn-primary" name="decision" value="approve" type="submit">Allow connection</button>
        <button class="btn btn-outline-secondary" name="decision" value="deny" type="submit">Cancel</button>
    </form>
</div>
@endsection
