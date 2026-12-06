@extends('layouts.account')
@section('title', 'Join a team')
@section('content')
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<a href="{{ route('participants.lobby', $event) }}">Back to the lobby</a>
<h1 class="h2 my-4">Join {{ $team->name }}</h1>
<section class="module-card">
    <p><strong>{{ $event->name }}</strong></p>
    @if ($event->scheduled_at)<p>@include('events.scheduled-start')</p>@endif
    @if ($registration->event_team_id === $team->id)
        <p>You are already on this team.</p>
        <a class="btn btn-primary" href="{{ route('participants.lobby', $event) }}">Open my lobby</a>
    @elseif ($canJoin)
        <p>You will join this team as {{ auth()->user()->name }}.</p>
        <form method="POST" action="{{ route('participants.teams.join', $event) }}">
            @csrf
            <input type="hidden" name="token" value="{{ $team->join_token }}">
            <input type="hidden" name="registration_id" value="{{ $registration->id }}">
            <button class="btn btn-primary">Join team</button>
        </form>
    @else
        <p>Team membership cannot be changed here. If you are already on another team, leave it from your lobby before joining a new one.</p>
        <a class="btn btn-primary" href="{{ route('participants.lobby', $event) }}">Open my lobby</a>
    @endif
</section>
@endsection
