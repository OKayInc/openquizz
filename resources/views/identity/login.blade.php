@extends('layouts.account')
@section('title', 'Sign in')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2 mb-4">Sign in</h1>
    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <label for="email" class="form-label">Email address</label>
        <input id="email" type="email" name="email" class="form-control mb-3" value="{{ old('email') }}" required autocomplete="email">
        <label for="password" class="form-label">Password</label>
        <input id="password" type="password" name="password" class="form-control mb-3" required autocomplete="current-password">
        <div class="form-check mb-3">
            <input id="remember" type="checkbox" name="remember" value="1" class="form-check-input">
            <label for="remember" class="form-check-label">Remember me</label>
        </div>
        <button type="submit" class="btn btn-primary w-100">Sign in</button>
    </form>
    <p class="mt-3"><a href="{{ route('password.request') }}">Forgot your password?</a></p>
    <p class="mb-0">New here? <a href="{{ route('register') }}">Create an account</a>.</p>
</div>
@endsection
