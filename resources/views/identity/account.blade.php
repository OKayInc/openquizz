@extends('layouts.account')
@section('title', 'Account settings')
@section('content')
<h1 class="h2 mb-4">Account settings</h1>
@if (auth()->user()->hasVerifiedEmail())
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="{{ route('account.api-tokens.index') }}" class="btn btn-outline-primary">Manage catalogue integrations</a>
        <a href="{{ route('account.integrations.index') }}" class="btn btn-outline-primary">Manage connected apps</a>
    </div>
@endif
<div class="row g-4">
    <div class="col-lg-6">
        <div class="module-card h-100">
            <h2>Profile</h2>
            <form method="POST" action="{{ route('account.update') }}">
                @csrf
                @method('PATCH')
                <label for="name" class="form-label">Name</label>
                <input id="name" name="name" class="form-control mb-3" value="{{ old('name', auth()->user()->name) }}" required maxlength="255" autocomplete="name">
                <label for="email" class="form-label">Email address</label>
                <input id="email" name="email" type="email" class="form-control mb-3" value="{{ old('email', auth()->user()->email) }}" required autocomplete="email">
                <p class="small text-secondary">Changing your email requires verification of the new address.</p>
                <label for="profile-password" class="form-label">Current password</label>
                <input id="profile-password" name="current_password" type="password" class="form-control mb-3" required autocomplete="current-password">
                <button class="btn btn-primary" type="submit">Save profile</button>
            </form>
            <h2 class="mt-4">Your time zone</h2>
            <p>{{ auth()->user()->timezone ?? 'Choose a time zone to view event times.' }}</p>
            <a href="{{ route('timezone.edit') }}" class="btn btn-outline-secondary">Choose time zone</a>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="module-card h-100">
            <h2>Change password</h2>
            <form method="POST" action="{{ route('account.password') }}">
                @csrf
                @method('PUT')
                <label for="current-password" class="form-label">Current password</label>
                <input id="current-password" name="current_password" type="password" class="form-control mb-3" required autocomplete="current-password">
                <label for="new-password" class="form-label">New password (at least 12 characters)</label>
                <input id="new-password" name="password" type="password" class="form-control mb-3" required minlength="12" maxlength="72" autocomplete="new-password">
                <label for="confirm-password" class="form-label">Confirm new password</label>
                <input id="confirm-password" name="password_confirmation" type="password" class="form-control mb-4" required autocomplete="new-password">
                <button class="btn btn-primary" type="submit">Change password</button>
            </form>
        </div>
    </div>
</div>
@endsection
