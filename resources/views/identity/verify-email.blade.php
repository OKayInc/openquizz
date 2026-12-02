@extends('layouts.account')
@section('title', 'Verify email')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2">Verify your email</h1>
    <p>Follow the verification link sent to <strong>{{ auth()->user()->email }}</strong>. A verified address is required to manage events or accept host invitations.</p>
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <button type="submit" class="btn btn-primary">Resend verification email</button>
    </form>
    <p class="mt-3 mb-0"><a href="{{ route('account') }}">Change your email address</a></p>
</div>
@endsection
