@extends('layouts.account')
@section('title', 'Forgot password')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2 mb-4">Reset your password</h1>
    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <label for="email" class="form-label">Email address</label>
        <input id="email" name="email" type="email" class="form-control mb-4" required value="{{ old('email') }}" autocomplete="email">
        <button type="submit" class="btn btn-primary w-100">Send reset link</button>
    </form>
</div>
@endsection
