@php($canInviteParticipants = \App\Domain\Participants\ManageParticipantInvitations::supports($event))
@if ($canInviteParticipants || $participantInvitations->total() > 0)
    <section id="participant-invitations" class="module-card mb-4">
        <h2>Participant invitations</h2>
        @if ($canInviteParticipants)
            <form method="POST" action="{{ route('events.participant-invitations.store', $event) }}" class="mb-3">
                @csrf
                <label for="participant-email" class="form-label">Participant email address</label>
                <input id="participant-email" name="email" type="email" class="form-control mb-2" maxlength="255" required>
                <p class="form-text">The recipient has seven days to register using this email address.</p>
                <button class="btn btn-primary">Send participant invitation</button>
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
