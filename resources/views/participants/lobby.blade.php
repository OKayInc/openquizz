@extends('layouts.account')
@section('title', 'Participant lobby')
@section('content')
<p data-game-join @if (!in_array($event->state, [\App\Domain\Events\EventState::Live, \App\Domain\Events\EventState::Paused, \App\Domain\Events\EventState::Completed], true)) hidden @endif><a class="btn btn-primary" href="{{ route('game.show', $event) }}">View live game</a></p>
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
@php($lobbyTeam = $snapshot['team'])
@php($isTeamEvent = $snapshot['event']['participation_mode'] === 'team')
@php($isCheckedIn = $snapshot['registration']['checked_in_at'] !== null)
@php($lobbyConfig = ['stateUrl' => $stateUrl, 'realtime' => $realtime, 'eventId' => $event->id, 'registrationId' => $registration->id, 'timezone' => $viewerTimezone])
<div id="participant-lobby" data-config="{{ json_encode($lobbyConfig) }}" data-initial="{{ json_encode($snapshot) }}">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
        <a href="{{ $snapshot['links']['registration'] ?? route('dashboard') }}" class="btn btn-outline-secondary btn-sm" data-manage-registration @if ($snapshot['links']['registration'] === null) hidden @endif>Manage my registration</a>
    </div>
    <p class="eyebrow text-secondary">Participant lobby</p>
    <h1 class="h2 mb-3" data-lobby-event>{{ $snapshot['event']['name'] }}</h1>
    <p data-event-start>{{ $snapshot['event']['start_label'] }}</p>
    <div class="lobby-sync small mb-4" role="status" aria-live="polite" data-lobby-sync data-state="ready">
        <span data-sync-message>This page shows your saved registration.</span>
        <span class="d-block text-secondary" data-sync-time></span>
        <span class="d-block text-secondary" data-sync-transport></span>
    </div>
    <noscript><p class="alert alert-info">Refresh this page to see changes made by the host. Your registration and check-in are saved when you leave this page.</p></noscript>
    <div data-lobby-private>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <section class="lobby-stat h-100">
                    <h2 class="h5">Event status</h2>
                    <p class="h4" data-event-state>{{ ucfirst($snapshot['event']['state']) }}</p>
                    <p class="mb-0" data-waiting-message>{{ match ($snapshot['event']['state']) { 'scheduled' => 'Waiting for the host to start.', 'live' => 'The event is live.', 'paused' => 'The event is paused.', 'completed' => 'The event has finished.', 'cancelled' => 'The event has been cancelled.', default => 'Waiting for an event update.' } }}</p>
                </section>
            </div>
            <div class="col-md-6">
                <section class="lobby-stat h-100">
                    <h2 class="h5">Your attendance</h2>
                    <p class="h4" data-check-in-status>{{ $isCheckedIn ? 'Checked in' : 'Not checked in' }}</p>
                    <p class="mb-0" data-check-in-time>{{ $snapshot['registration']['checked_in_label'] ?? '' }}</p>
                    <p class="small mt-2 mb-0">Check-in stays saved if your connection drops.</p>
                </section>
            </div>
        </div>
        <section class="module-card mb-4">
            <h2>Check in</h2>
            <p data-check-in-policy>
                @if ($isCheckedIn)
                    You are checked in. Keep this lobby open for event updates.
                @elseif ($isTeamEvent && $lobbyTeam === null)
                    Join or create a team before checking in.
                @elseif ($snapshot['event']['check_in_open'])
                    Check-in is open. Confirm when you are ready to participate.
                @else
                    The host has not opened participant check-in. They can also check you in from the roster.
                @endif
            </p>
            <form method="POST" action="{{ route('participants.check-in', $event) }}" data-check-in-form @if (! $snapshot['can']['check_in']) hidden @endif>
                @csrf
                <input type="hidden" name="registration_id" value="{{ $registration->id }}" data-registration-id>
                <input type="hidden" name="expected_team_id" value="{{ $lobbyTeam['id'] ?? '' }}" data-expected-team-id>
                <fieldset data-check-in-action @disabled(! $snapshot['can']['check_in'])>
                    <button class="btn btn-primary" name="confirm_check_in" value="1">I’m here — check me in</button>
                </fieldset>
            </form>
        </section>
        @if ($isTeamEvent)
            <section class="module-card mb-4">
                <h2>Your team</h2>
                <div data-team-current @if ($lobbyTeam === null) hidden @endif>
                    <h3 class="h4" data-team-name>{{ $lobbyTeam['name'] ?? '' }}</h3>
                    <h4 class="h6 mt-3">Team members</h4>
                    <ul data-team-members>
                        @foreach ($lobbyTeam['members'] ?? [] as $member)<li>{{ $member['name'] }}{{ $member['captain'] ? ' (captain)' : '' }}</li>@endforeach
                    </ul>
                    <div class="mt-4" data-team-share>
                        @include('participants.join-link', ['shareId' => 'team-join-link', 'shareUrl' => $lobbyTeam['join_url'] ?? '', 'shareTitle' => 'Invite teammates', 'shareDescription' => 'Share this link with your teammates. They must register for the event before joining your team.'])
                        <details class="mt-3">
                            <summary>Show team join code</summary>
                            <p class="small text-break mt-2 font-monospace" data-team-token>{{ $lobbyTeam['join_token'] ?? '' }}</p>
                        </details>
                    </div>
                    <div class="d-flex flex-wrap gap-3 mt-4" data-team-membership-controls @if (! $snapshot['can']['change_team']) hidden @endif>
                        <details>
                            <summary class="btn btn-outline-secondary btn-sm">Replace team join link</summary>
                            <form method="POST" action="{{ $lobbyTeam['rotate_url'] ?? '' }}" class="mt-3" data-team-rotate-form>
                                @csrf
                                @method('PATCH')
                                <fieldset data-team-rotate-action @disabled(! $snapshot['can']['rotate_team_link'])>
                                    <p>Existing team links and QR codes will stop working. Current members stay on the team.</p>
                                    <button class="btn btn-outline-secondary btn-sm" name="confirm_rotate" value="1">Confirm replacement</button>
                                </fieldset>
                            </form>
                        </details>
                        <details>
                            <summary class="btn btn-outline-danger btn-sm">Leave team</summary>
                            <form method="POST" action="{{ route('participants.teams.leave', $event) }}" class="mt-3">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="registration_id" value="{{ $registration->id }}" data-registration-id>
                                <input type="hidden" name="expected_team_id" value="{{ $lobbyTeam['id'] ?? '' }}" data-expected-team-id>
                                <fieldset data-team-action @disabled(! $snapshot['can']['change_team'])>
                                    <p>Your event registration stays active. Leaving the team clears your check-in, and you can then join another team.</p>
                                    <button class="btn btn-outline-danger btn-sm" name="confirm_leave" value="1">Confirm leaving team</button>
                                </fieldset>
                            </form>
                        </details>
                    </div>
                </div>
                <div data-team-missing @if ($lobbyTeam !== null) hidden @endif>
                    <p>You have registered for this team event. Create your team or join one using a teammate’s link or join code.</p>
                    <div class="row g-4" data-team-join-area @if (! $snapshot['can']['change_team']) hidden @endif>
                        <div class="col-md-6">
                            <form method="POST" action="{{ route('participants.teams.store', $event) }}">
                                @csrf
                                <input type="hidden" name="registration_id" value="{{ $registration->id }}" data-registration-id>
                                <fieldset data-team-action @disabled(! $snapshot['can']['change_team'])>
                                    <legend class="h5">Create a team</legend>
                                    <label for="team-name" class="form-label">Team name</label>
                                    <input id="team-name" name="name" required maxlength="100" class="form-control mb-3" value="{{ is_string(old('name')) ? old('name') : '' }}">
                                    <button class="btn btn-primary">Create and join team</button>
                                </fieldset>
                            </form>
                        </div>
                        <div class="col-md-6">
                            <form method="POST" action="{{ route('participants.teams.join', $event) }}">
                                @csrf
                                <input type="hidden" name="registration_id" value="{{ $registration->id }}" data-registration-id>
                                <fieldset data-team-action @disabled(! $snapshot['can']['change_team'])>
                                    <legend class="h5">Join a team</legend>
                                    <label for="team-token" class="form-label">Team join code</label>
                                    <input id="team-token" name="token" required maxlength="64" class="form-control mb-3 font-monospace" autocomplete="off" autocapitalize="none" spellcheck="false" value="{{ is_string(old('token')) ? old('token') : '' }}">
                                    <button class="btn btn-primary">Join team</button>
                                </fieldset>
                            </form>
                        </div>
                    </div>
                    <p class="text-secondary mb-0" data-team-closed @if ($snapshot['can']['change_team']) hidden @endif>Team changes are closed. Contact the event host if you need help.</p>
                </div>
            </section>
        @endif
    </div>
    <div class="alert alert-info" data-lobby-denied hidden>
        <p class="mb-3">Your access to this lobby has changed. Open your dashboard to check your current registration or sign in again.</p>
        <a class="btn btn-outline-primary" href="{{ route('dashboard') }}">Open dashboard</a>
    </div>
</div>
@endsection
