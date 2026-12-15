<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Account') · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<a class="visually-hidden-focusable skip-link" href="#main">Skip to content</a>
<div class="container page-shell">
    <header class="d-flex flex-wrap align-items-center justify-content-between gap-3 py-4 border-bottom border-secondary-subtle">
        <a class="brand d-flex align-items-center gap-3 text-decoration-none" href="{{ route('home') }}">
            <span class="brand-mark" aria-hidden="true">T</span><span>Trivia System</span>
        </a>
        <nav aria-label="Account navigation" class="d-flex flex-wrap align-items-center gap-3">
            <a href="{{ route('participants.index') }}">Find an event</a>
            <a href="{{ route('timezone.edit') }}">Time zone ({{ \App\Support\ViewerTime::zone(request()) }})</a>
            @auth
                <a href="{{ route('dashboard') }}">Dashboard</a>
                <a href="{{ route('account') }}">Account</a>
                @if (auth()->user()->hasVerifiedEmail())
                    <a href="{{ route('account.api-tokens.index') }}">Integrations</a>
                    <a href="{{ route('account.integrations.index') }}">Connected apps</a>
                @endif
                @can('access-system')
                    <a href="{{ route('system.users') }}">System</a>
                @endcan
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-outline-secondary btn-sm" type="submit">Sign out</button>
                </form>
            @else
                <a href="{{ route('login') }}">Sign in</a>
                <a href="{{ route('register') }}" class="btn btn-primary btn-sm">Register</a>
            @endauth
        </nav>
    </header>
    <main id="main" class="py-5">
        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger" role="alert">
                <p class="fw-semibold mb-2">Please correct the following:</p>
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @yield('content')
    </main>
    <footer class="py-4 border-top border-secondary-subtle text-secondary small">Trivia System · MIT licensed</footer>
</div>
</body>
</html>
