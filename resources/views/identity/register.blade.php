@extends('layouts.account')
@section('title', 'Register')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2 mb-4">Create an account</h1>
    <form method="POST" action="{{ route('register.store') }}">
        @csrf
        <label for="name" class="form-label">Name</label>
        <input id="name" name="name" class="form-control mb-3" value="{{ old('name') }}" required maxlength="255" autocomplete="name">
        <label for="email" class="form-label">Email address</label>
        <input id="email" type="email" name="email" class="form-control mb-3" value="{{ old('email') }}" required maxlength="255" autocomplete="email">
        @include('identity.timezone-field', ['selected' => null])
        <label for="password" class="form-label">Password (at least 12 characters)</label>
        <input id="password" type="password" name="password" class="form-control mb-3" required minlength="12" maxlength="72" autocomplete="new-password">
        <label for="password_confirmation" class="form-label">Confirm password</label>
        <input id="password_confirmation" type="password" name="password_confirmation" class="form-control mb-4" required autocomplete="new-password">
        <button type="submit" class="btn btn-primary w-100">Register</button>
    </form>
    <p class="mt-3 mb-0">Already registered? <a href="{{ route('login') }}">Sign in</a>.</p>
</div>
@endsection
