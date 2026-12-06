@php($canInviteParticipants = \App\Domain\Participants\ManageParticipantInvitations::supports($event))
@if ($canInviteParticipants || $participantInvitations->total() > 0)
    <section id="participant-invitations" class="module-card mb-4">
        <h2>Participant invitations</h2>
        @if ($canInviteParticipants)
            <form method="POST" action="{{ route('events.participant-invitations.store', $event) }}" class="mb-3">
                @csrf
                <input type="hidden" name="invitation_kind" value="participant">
                <label for="participant-emails" class="form-label">Participant email addresses</label>
                <textarea id="participant-emails" name="email" class="form-control" rows="3" required maxlength="32768" aria-describedby="participant-emails-help">{{ old('invitation_kind') === 'participant' && is_string(old('email')) ? old('email') : '' }}</textarea>
                <p id="participant-emails-help" class="form-text">Separate email addresses with commas, semicolons, or line breaks. Up to 100 addresses per submission.</p>
                <p class="form-text">Each recipient has seven days to register using their invited email address.</p>
                <button class="btn btn-primary">Send participant invitations</button>
            </form>
        @endif
        @if ($participantInvitations->isNotEmpty())
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Email</th><th scope="col">Status</th><th scope="col">Expires</th><th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($participantInvitations as $invitation)
                            <tr>
                                <td class="text-break">{{ $invitation->email }}</td>
                                <td>{{ $invitation->status === 'pending' && ! $invitation->isPending() ? 'Expired' : ucfirst($invitation->status) }}</td>
                                <td>{{ \App\Support\ViewerTime::format($invitation->expires_at, $viewerTimezone) }}</td>
                                <td>
                                    @if ($invitation->isPending())
                                        <form method="POST" action="{{ route('events.participant-invitations.destroy', [$event, $invitation]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger">Revoke<span class="visually-hidden"> invitation for {{ $invitation->email }}</span></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        {{ $participantInvitations->links() }}
    </section>
@endif
