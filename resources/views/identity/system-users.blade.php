@extends('layouts.account')
@section('title', 'System users')
@section('content')
<h1 class="h2 mb-4">System users</h1>
<div class="module-card">
    <p>Event creation eligibility is independent of existing event memberships. Changing eligibility does not revoke co-host access.</p>
    @foreach ($users as $user)
        <div class="border-top py-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <strong>{{ $user->name }}</strong> · {{ $user->email }}
                <span class="small text-secondary">{{ $user->hasVerifiedEmail() ? 'Verified' : 'Unverified' }}</span>
                @if ($user->is_system_owner)
                    <span class="badge text-bg-secondary">System owner</span>
                @endif
            </div>
            @unless ($user->is_system_owner)
                <form method="POST" action="{{ route('system.users.update', $user) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="can_create_events" value="{{ $user->can_create_events ? 0 : 1 }}">
                    <button class="btn btn-outline-secondary btn-sm">{{ $user->can_create_events ? 'Revoke creation eligibility' : 'Allow event creation' }}</button>
                </form>
            @endunless
        </div>
    @endforeach
    {{ $users->links() }}
</div>
@endsection
