@extends('layouts.account')
@section('title', $event->name)
@section('content')
@php($canViewQuestions = \App\Domain\Gameplay\PlayRules::isHost(auth()->user(), $event))
@php($viewerTimezone = \App\Support\ViewerTime::zone(request()))
<a href="{{ route('dashboard') }}">Back to dashboard</a>
<h1 class="h2 my-4 text-break">{{ $event->name }}</h1>
@include('events.invitation-results')
<p>Status: {{ ucfirst($event->state->value) }}</p>
@if ($event->scheduled_at)
    <p><strong>Scheduled start (event local time)</strong> @include('events.scheduled-start', ['eventTimeFirst' => true, 'showBothTimes' => true])</p>
@endif
@if ($event->state === \App\Domain\Events\EventState::Draft)
    <section class="module-card mb-4">
        <h2>Event details</h2>
        <form method="POST" action="{{ route('events.update', $event) }}">
            @csrf
            @method('PATCH')
            <label for="name" class="form-label">Name</label>
            <input id="name" name="name" class="form-control mb-3" required maxlength="255" value="{{ old('name', $event->name) }}">
            <button class="btn btn-primary">Save name</button>
            <a class="btn btn-outline-primary" href="{{ route('events.settings.edit', $event) }}">Configure event</a>
        </form>
    </section>
@endif
<section class="module-card mb-4">
    <h2>Live game</h2>
    @if ($canViewQuestions)
        <p>Control question order, the game timer, pause/resume and answer reveal.</p>
        <a class="btn btn-primary" href="{{ route('game.show', $event) }}">Open live game controller</a>
    @else
        <a class="btn btn-primary" href="{{ route('game.show', $event) }}">Open player view</a>
    @endif
    @if ($event->state === \App\Domain\Events\EventState::Completed && $canViewQuestions)
        <a class="btn btn-outline-primary" href="{{ route('events.statistics', $event) }}">Results by category</a>
    @endif
</section>
@if ($canViewQuestions)
<section class="module-card mb-4">
    <h2>Review and publication</h2>
    <p>Check event readiness, preview questions and manage publication.</p>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-primary" href="{{ route('events.publication.review', $event) }}">Review &amp; publish</a>
        <a class="btn btn-outline-primary" href="{{ route('events.preview', $event) }}">Audience preview</a>
    </div>
</section>
@endif
<section class="module-card mb-4">
    <h2>Participant registration</h2>
    @if ($event->state === \App\Domain\Events\EventState::Scheduled)
        @include('participants.join-link', ['shareId' => 'event-join-link', 'shareUrl' => route('participants.entry', $event), 'shareTitle' => 'Join '.$event->name, 'shareDescription' => $event->visibility === \App\Domain\Events\EventVisibility::Public ? 'Share this link or QR code with participants. They will sign in and complete registration.' : 'This event requires a participant email invitation. Share this link with invited participants to return to registration or the lobby.'])
        @if (\App\Domain\Participants\RegisterParticipant::isPubliclyAvailable($event))
            <a class="btn btn-outline-primary mt-3" href="{{ route('participants.show', $event) }}">Public event page</a>
        @endif
    @else
        <p class="mb-0 text-secondary">Public registration is unavailable for this event.</p>
    @endif
</section>
@include('events.participant-invitations')
@include('events.teams')
<section id="participants" class="module-card mb-4">
    <h2>Registered participants ({{ $registrations->total() }})</h2>
    @php($canDeregister = $event->state === \App\Domain\Events\EventState::Scheduled)
    @php($canCheckIn = $canDeregister && ! $event->payment_required)
    @php($teamEvent = $event->participation_mode === \App\Domain\Participants\ParticipationMode::Team)
    <p><strong>{{ $checkInCount }}</strong> {{ $checkInCount === 1 ? 'participant checked in' : 'participants checked in' }}.</p>
    @if ($betweenQuestions)
        <p class="small text-secondary">Check in late arrivals before opening the next question. Only checked-in players can compete.</p>
    @endif
    @if ($canCheckIn)
        <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
            <span>Participant self check-in is <strong>{{ $event->check_in_open ? 'open' : 'closed' }}</strong>.</span>
            <form method="POST" action="{{ route('events.check-in.update', $event) }}">
                @csrf
                @method('PATCH')
                <button class="btn btn-outline-primary btn-sm" name="check_in_open" value="{{ $event->check_in_open ? '0' : '1' }}">{{ $event->check_in_open ? 'Close participant check-in' : 'Open participant check-in' }}</button>
            </form>
        </div>
        <p class="small text-secondary">You can mark attendance here while self check-in is closed. Team members need a team before check-in. Changing a team clears that participant’s check-in.</p>
    @endif
    @if ($registrations->isNotEmpty())
        @if ($canDeregister && $event->payment_required)
            @php($refundQuote = \App\Domain\Billing\RefundPolicy::quote($event, $refundAsOf))
            <p>{{ \App\Domain\Billing\RefundPolicy::termsDescription($event, $viewerTimezone) }}</p>
            <p>{{ \App\Domain\Billing\RefundPolicy::notice($event, $refundAsOf) }}</p>
        @endif
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th scope="col">Name</th><th scope="col">Registered</th>
                        @if ($teamEvent)<th scope="col">Team</th>@endif
                        <th scope="col">Attendance</th>
                        @if ($canDeregister)<th scope="col">Action</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($registrations as $registration)
                        <tr>
                            <td class="text-break">
                                {{ $registration->participant_name }}
                                @if ($registration->conflicting_user_id !== null)
                                    <span class="badge text-bg-secondary">Ineligible to compete</span>
                                @endif
                            </td>
                            <td>{{ $registration->created_at ? \App\Support\ViewerTime::format($registration->created_at, $viewerTimezone) : '—' }}</td>
                            @if ($teamEvent)
                                <td>
                                    <span>{{ $registration->team_name ?? 'No team yet' }}</span>
                                    @if ($registration->captain_user_id === $registration->user_id)
                                        <span class="badge text-bg-primary">Captain</span>
                                    @elseif ($registration->event_team_id && ! $registration->conflicting_user_id && ($canCheckIn || ($betweenQuestions && $registration->checked_in_at)))
                                        <form method="POST" action="{{ route('events.teams.captain', [$event, $registration->event_team_id]) }}" class="mt-2">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="registration_id" value="{{ $registration->id }}">
                                            <button class="btn btn-sm btn-outline-primary">Make captain<span class="visually-hidden"> {{ $registration->participant_name }} of {{ $registration->team_name }}</span></button>
                                        </form>
                                    @endif
                                    @if ($canCheckIn && $registration->conflicting_user_id === null)
                                        @php($createTeamErrors = $errors->getBag('createTeamFor-'.$registration->id))
                                        <details class="mt-2" @if ($createTeamErrors->any()) open @endif>
                                            <summary class="btn btn-sm btn-outline-primary">Change team<span class="visually-hidden"> for {{ $registration->participant_name }}</span></summary>
                                            @if ($teams->isNotEmpty())
                                                <form method="POST" action="{{ route('events.registrations.team', [$event, $registration->id]) }}" class="mt-2">
                                                    @csrf
                                                    @method('PATCH')
                                                    <label for="assign-team-{{ $registration->id }}" class="form-label">Existing team<span class="visually-hidden"> for {{ $registration->participant_name }}</span></label>
                                                    <select id="assign-team-{{ $registration->id }}" name="team_id" class="form-select form-select-sm mb-2">
                                                        <option value="">No team</option>
                                                        @foreach ($teams as $team)<option value="{{ $team->id }}" @selected($registration->event_team_id === $team->id)>{{ $team->name }}</option>@endforeach
                                                    </select>
                                                    <button class="btn btn-sm btn-primary">Save team</button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('events.registrations.team.create', [$event, $registration->id]) }}" class="mt-3">
                                                @csrf
                                                @if ($registrations->currentPage() > 1)
                                                    <input type="hidden" name="participants_page" value="{{ $registrations->currentPage() }}">
                                                @endif
                                                <label for="new-team-{{ $registration->id }}" class="form-label">New team name<span class="visually-hidden"> for {{ $registration->participant_name }}</span></label>
                                                <input id="new-team-{{ $registration->id }}" name="name" class="form-control form-control-sm mb-2" required maxlength="100"
                                                    value="{{ $createTeamErrors->any() && is_string(old('name')) ? old('name') : '' }}"
                                                    @if ($createTeamErrors->has('name')) aria-invalid="true" aria-describedby="new-team-error-{{ $registration->id }}" @endif>
                                                @if ($createTeamErrors->has('name'))
                                                    <p id="new-team-error-{{ $registration->id }}" class="text-danger small mb-2" role="alert">{{ $createTeamErrors->first('name') }}</p>
                                                @endif
                                                <button class="btn btn-sm btn-primary" type="submit">Create team and assign<span class="visually-hidden"> {{ $registration->participant_name }}</span></button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            @endif
                            <td>
                                <span class="badge {{ $registration->checked_in_at ? 'text-bg-success' : 'text-bg-light' }}">{{ $registration->checked_in_at ? 'Checked in' : 'Not checked in' }}</span>
                                @if ($registration->checked_in_at)<span class="d-block small text-secondary mt-1">{{ \App\Support\ViewerTime::format($registration->checked_in_at, $viewerTimezone) }}</span>@endif
                                @if (($canCheckIn || ($betweenQuestions && ! $registration->checked_in_at)) && $registration->conflicting_user_id === null && (! $teamEvent || $registration->event_team_id !== null))
                                    <form method="POST" action="{{ route('events.registrations.check-in', [$event, $registration->id]) }}" class="mt-2">
                                        @csrf
                                        @method('PATCH')
                                        <button class="btn btn-sm btn-outline-secondary" name="present" value="{{ $registration->checked_in_at ? '0' : '1' }}">{{ $registration->checked_in_at ? 'Undo check-in' : 'Check in' }}<span class="visually-hidden"> {{ $registration->participant_name }}</span></button>
                                    </form>
                                @endif
                            </td>
                            @if ($canDeregister)
                                <td>
                                    <details>
                                        <summary class="btn btn-sm btn-outline-danger">Deregister<span class="visually-hidden"> {{ $registration->participant_name }}</span></summary>
                                        <form method="POST" action="{{ route('events.registrations.destroy', [$event, $registration->id]) }}" class="mt-2">
                                            @csrf
                                            @method('DELETE')
                                            @isset($refundQuote)
                                                <input type="hidden" name="refund_quote" value="{{ $refundQuote }}">
                                            @endisset
                                            <p class="mb-2">Remove {{ $registration->participant_name }} from this event?</p>
                                            <button class="btn btn-sm btn-danger" name="confirm_removal" value="1">Confirm removal</button>
                                        </form>
                                    </details>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $registrations->links() }}
        @if ($canDeregister)
            <a class="btn btn-outline-danger" href="{{ route('events.registrations.confirm-clear', $event) }}">Deregister all participants</a>
        @endif
    @elseif ($registrations->total() > 0)
        <a href="{{ $registrations->url(1) }}">View the first page of participants</a>
    @else
        <p class="mb-0 text-secondary">No participants have registered yet.</p>
    @endif
</section>
@include('participants.paid-deregistrations', ['nameHeading' => 'Participant', 'nameRelation' => 'user'])
@if ($canViewQuestions)
<section class="module-card mb-4">
    <h2>Questions</h2>
    <p>Manage the questions and categories for this event.</p>
    <a class="btn btn-primary" href="{{ route('events.questions.index', $event) }}">Question bank</a>
</section>
@endif
<section class="module-card mb-4">
    <h2>Active hosts</h2>
    @foreach ($event->hosts as $host)
        <div class="border-top d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
            <div>{{ $host->name }} · {{ $host->email }}
                @if ($host->id === $event->created_by)
                    <span class="badge text-bg-secondary">Creator</span>
                @endif
            </div>
            @if ($event->hosts->count() > 1 && ($host->id !== $event->created_by || auth()->user()->is_system_owner))
                <form method="POST" action="{{ route('events.hosts.remove', [$event, $host]) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline-danger btn-sm">Remove {{ $host->name }}</button>
                </form>
            @endif
        </div>
    @endforeach
</section>
<section class="module-card">
    <h2>Invite co-hosts</h2>
    <form method="POST" action="{{ route('events.invite', $event) }}">
        @csrf
        <input type="hidden" name="invitation_kind" value="host">
        <label for="cohost-emails" class="form-label">Email addresses</label>
        <textarea id="cohost-emails" name="email" class="form-control" rows="3" required maxlength="32768" aria-describedby="cohost-emails-help">{{ old('invitation_kind') === 'host' && is_string(old('email')) ? old('email') : '' }}</textarea>
        <p id="cohost-emails-help" class="form-text">Separate email addresses with commas, semicolons, or line breaks. Up to 100 addresses per submission.</p>
        <button class="btn btn-primary">Send invitations</button>
    </form>
    <h3 class="mt-4">Invitations</h3>
    @forelse ($event->invitations as $invitation)
        <div class="border-top d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
            <span>{{ $invitation->email }} · {{ $invitation->status === 'pending' && ! $invitation->isPending() ? 'Expired' : ucfirst($invitation->status) }}</span>
            @if ($invitation->isPending())
                <form method="POST" action="{{ route('events.invitations.cancel', [$event, $invitation]) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline-danger btn-sm">Cancel invitation</button>
                </form>
            @endif
        </div>
    @empty
        <p class="text-secondary mb-0">No invitations yet.</p>
    @endforelse
</section>
@endsection
