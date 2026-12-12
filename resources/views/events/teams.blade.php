@if ($event->participation_mode === \App\Domain\Participants\ParticipationMode::Team)
    @php($canManageTeams = $event->state === \App\Domain\Events\EventState::Scheduled && ! $event->payment_required)
    <section id="teams" class="module-card mb-4">
        <h2>Teams ({{ $teams->count() }})</h2>
        <p>Participants can create or join a team after registering.
            @if ($canManageTeams) To create a team for a participant, open <strong>Change team</strong> in the <a href="#participants">roster</a>. @endif
        </p>
        @if ($canManageTeams)
            <form method="POST" action="{{ route('events.teams.store', $event) }}" class="row g-3 align-items-end mb-4">
                @csrf
                <div class="col-sm-8">
                    <label for="host-team-name" class="form-label">New team name</label>
                    <input id="host-team-name" name="name" required maxlength="100" class="form-control" value="{{ $errors->has('name') && is_string(old('name')) ? old('name') : '' }}">
                </div>
                <div class="col-sm-4"><button class="btn btn-primary">Create team</button></div>
            </form>
        @endif
        @forelse ($teams as $team)
            <div class="border-top py-3">
                <h3 class="h5">{{ $team->name }} <span class="badge text-bg-light">{{ $team->registrations_count }} {{ $team->registrations_count === 1 ? 'member' : 'members' }}</span></h3>
                @if ($team->registrations_count && ! $team->captain_user_id && $event->team_answer_mode === 'captain')
                    <p class="small text-secondary">No captain assigned. <a href="#participants">Choose a captain in the roster</a> before this team plays.</p>
                @endif
                @if ($canManageTeams)
                    <details class="mt-2">
                        <summary>Share team link</summary>
                        <div class="mt-3">
                            @include('participants.join-link', ['shareId' => 'team-link-'.$team->id, 'shareUrl' => $team->joinUrl(), 'shareTitle' => 'Join '.$team->name, 'shareDescription' => 'Recipients must register for the event before joining this team.'])
                        </div>
                    </details>
                    <div class="d-flex flex-wrap gap-3 mt-3">
                        <details>
                            <summary class="btn btn-outline-primary btn-sm">Rename team</summary>
                            <form method="POST" action="{{ route('events.teams.update', [$event, $team]) }}" class="mt-3">
                                @csrf
                                @method('PATCH')
                                <label for="team-name-{{ $team->id }}" class="form-label">Team name</label>
                                <input id="team-name-{{ $team->id }}" name="name" required maxlength="100" class="form-control mb-2" value="{{ $team->name }}">
                                <button class="btn btn-primary btn-sm">Save team name</button>
                            </form>
                        </details>
                        <details>
                            <summary class="btn btn-outline-secondary btn-sm">Replace join link</summary>
                            <form method="POST" action="{{ route('events.teams.rotate', [$event, $team]) }}" class="mt-3">
                                @csrf
                                @method('PATCH')
                                <p>Existing team links and QR codes will stop working. Current members stay on the team.</p>
                                <button class="btn btn-outline-secondary btn-sm" name="confirm_rotate" value="1">Confirm replacement</button>
                            </form>
                        </details>
                        <details>
                            <summary class="btn btn-outline-danger btn-sm">Disband team</summary>
                            <form method="POST" action="{{ route('events.teams.destroy', [$event, $team]) }}" class="mt-3">
                                @csrf
                                @method('DELETE')
                                <p>Disband {{ $team->name }}? Members stay registered for the event, but their team membership and check-in are cleared.</p>
                                <button class="btn btn-danger btn-sm" name="confirm_disband" value="1">Confirm disbanding</button>
                            </form>
                        </details>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-secondary mb-0">No teams have been created yet.</p>
        @endforelse
    </section>
@endif
