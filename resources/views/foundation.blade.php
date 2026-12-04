<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="A self-hosted, open-source trivia system.">
    <title>{{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<a class="visually-hidden-focusable skip-link" href="#main">Skip to content</a>
<div class="container page-shell">
    <header class="d-flex align-items-center justify-content-between gap-3 py-4 border-bottom border-secondary-subtle">
        <a class="brand d-flex align-items-center gap-3 text-decoration-none" href="{{ route('home') }}">
            <span class="brand-mark" aria-hidden="true">T</span><span>Trivia System</span>
        </a>
        <nav class="d-flex flex-wrap align-items-center gap-3" aria-label="Account navigation">
            <a href="{{ route('participants.index') }}">Find an event</a>
            @auth
                <a class="btn btn-primary" href="{{ route('dashboard') }}">Dashboard</a>
                <form method="POST" action="{{ route('logout') }}">@csrf <button class="btn btn-outline-secondary">Sign out</button></form>
            @else
                <a href="{{ route('login') }}">Sign in</a>
                <a class="btn btn-primary" href="{{ route('register') }}">Register</a>
            @endauth
        </nav>
    </header>
    <main id="main">
        <section class="hero row align-items-center g-4">
            <div class="col-lg-8">
                <p class="eyebrow">SELF-HOSTED · OPEN SOURCE</p>
                <h1>A fair game starts<br class="d-none d-md-block"> with a solid foundation.</h1>
                <p class="lead mt-4">One trivia engine. A shared screen. Every player in the game.</p>
                <p class="text-secondary mb-0">Prepare trivia events or browse public events to register. Live gameplay arrives in later milestones.</p>
            </div>
            <div class="col-lg-4">
                <div class="foundation-card">
                    <span class="status-dot" aria-hidden="true"></span>
                    <p class="eyebrow mt-4 mb-2">FOUNDATION INSTALLED</p>
                    <h2>Ready to build.</h2>
                    <p class="mb-0 text-secondary">Laravel · Blade · Bootstrap<br>Redis · Echo · Reverb</p>
                </div>
            </div>
        </section>
        @if ($diagnostics)
        <section id="foundation-probe" class="probe-panel mb-5" data-config="{{ json_encode($realtime) }}" aria-labelledby="probe-title">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-4">
                <div>
                    <p class="eyebrow">LOCAL DEVELOPMENT</p>
                    <h2 id="probe-title">Check live delivery</h2>
                    <p class="text-secondary mb-3">Send a test through the application, Redis worker, and Reverb.</p>
                </div>
                <button type="button" class="btn btn-primary px-4 py-3" id="probe-send" disabled>Send test</button>
            </div>
            <div class="probe-status" role="status" aria-live="polite" id="probe-status">Connecting to Reverb…</div>
            <noscript><p class="mt-3">Enable JavaScript to check WebSocket delivery.</p></noscript>
            <p class="small text-secondary mt-3 mb-0">A queued request only passes once its WebSocket message arrives. This check is unavailable in production.</p>
        </section>
        @endif
        <section class="mb-5" aria-labelledby="modules-title">
            <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-4">
                <h2 id="modules-title">The building blocks</h2>
                <span class="small text-secondary">Seven modules. One source of truth.</span>
            </div>
            <div class="row g-3">
                @foreach ([
                    ['01', 'Identity', 'Owner authority and event-scoped host access.'],
                    ['02', 'Events', 'Event records and lifecycle transitions.'],
                    ['03', 'Questions', 'Answer types for text, numbers, dates, and choices.'],
                    ['04', 'Participants', 'Individual and team participation modes.'],
                    ['05', 'Gameplay', 'Question phases and server-side answer windows.'],
                    ['06', 'Scoring', 'Correct, incorrect, and unanswered outcomes.'],
                    ['07', 'Billing', 'Independent payment and password admission gates.'],
                ] as [$number, $title, $description])
                <div class="col-md-6 col-xl-4">
                    <article class="module-card h-100">
                        <span class="module-number">{{ $number }}</span>
                        <h3>{{ $title }}</h3>
                        <p class="text-secondary mb-0">{{ $description }}</p>
                    </article>
                </div>
                @endforeach
                <div class="col-md-6 col-xl-8">
                    <article class="next-card h-100">
                        <p class="eyebrow">AVAILABLE · M1</p>
                        <h3>People, events, and co-hosts.</h3>
                        <p class="text-secondary mb-0">Register, verify your email, and manage your assigned events.</p>
                    </article>
                </div>
            </div>
        </section>
    </main>
    <footer class="d-flex flex-wrap justify-content-between gap-2 py-4 border-top border-secondary-subtle text-secondary small">
        <span>Trivia System · MIT licensed</span><span>Your server. Your game.</span>
    </footer>
</div>
</body>
</html>
