@extends('layouts.account')
@section('title', $event->name)
@section('content')
<a href="{{ route('dashboard') }}">Back to dashboard</a>
<h1 class="h2 my-4">{{ $event->name }}</h1>
<p>Status: {{ ucfirst($event->state->value) }}</p>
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
    <h2>Review and publication</h2>
    <p>Check event readiness, preview questions and manage publication.</p>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-primary" href="{{ route('events.publication.review', $event) }}">Review &amp; publish</a>
        <a class="btn btn-outline-primary" href="{{ route('events.preview', $event) }}">Audience preview</a>
    </div>
</section>
<section class="module-card mb-4">
    <h2>Participant registration</h2>
    @if (\App\Domain\Participants\RegisterParticipant::isPubliclyAvailable($event))
        <p>Share the public event page with participants.</p>
        <a class="btn btn-outline-primary" href="{{ route('participants.show', $event) }}">Public event page</a>
    @else
        <p class="mb-0 text-secondary">Public registration is unavailable for this event.</p>
    @endif
</section>
<section id="participants" class="module-card mb-4">
    <h2>Registered participants ({{ $registrations->total() }})</h2>
    @if ($registrations->isNotEmpty())
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr><th scope="col">Name</th><th scope="col">Registered (UTC)</th></tr>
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
                            <td>{{ $registration->created_at?->utc()->format('Y-m-d H:i') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $registrations->links() }}
    @elseif ($registrations->total() > 0)
        <a href="{{ $registrations->url(1) }}">View the first page of participants</a>
    @else
        <p class="mb-0 text-secondary">No participants have registered yet.</p>
    @endif
</section>
<section class="module-card mb-4">
    <h2>Questions</h2>
    <p>Manage the questions and categories for this event.</p>
    <a class="btn btn-primary" href="{{ route('events.questions.index', $event) }}">Question bank</a>
</section>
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
    <h2>Invite a co-host</h2>
    <form method="POST" action="{{ route('events.invite', $event) }}">
        @csrf
        <label for="email" class="form-label">Email address</label>
        <input id="email" type="email" name="email" class="form-control mb-3" required maxlength="255" value="{{ old('email') }}">
        <button class="btn btn-primary">Send invitation</button>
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
