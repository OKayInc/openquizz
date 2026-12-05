@extends('layouts.account')
@section('title', 'Your time zone')
@section('content')
<div class="module-card mx-auto" style="max-width: 34rem">
    <h1 class="h2 mb-3">Choose your time zone</h1>
    @auth
        <p>Choose the time zone to use when viewing event times. You can change it in your account settings.</p>
    @else
        <p>Your choice applies to event times during this browsing session.</p>
    @endauth
    <form method="POST" action="{{ route('timezone.update') }}">
        @csrf
        @method('PUT')
        @include('identity.timezone-field', ['selected' => auth()->check() ? auth()->user()->timezone : session('viewer_timezone')])
        <button type="submit" class="btn btn-primary">Save time zone</button>
    </form>
</div>
@endsection
