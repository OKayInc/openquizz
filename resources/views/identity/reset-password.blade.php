@extends('layouts.account')
@section('title', 'Choose a new password')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2 mb-4">Choose a new password</h1>
    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label for="email" class="form-label">Email address</label>
        <input id="email" name="email" type="email" class="form-control mb-3" required value="{{ old('email', request('email')) }}" autocomplete="email">
        <label for="password" class="form-label">New password (at least 12 characters)</label>
        <input id="password" name="password" type="password" class="form-control mb-3" required minlength="12" maxlength="72" autocomplete="new-password">
        <label for="password_confirmation" class="form-label">Confirm password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" class="form-control mb-4" required autocomplete="new-password">
        <button type="submit" class="btn btn-primary w-100">Reset password</button>
    </form>
</div>
@endsection
