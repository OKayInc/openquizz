@extends('layouts.account')
@section('title', 'Generation schedules')
@section('content')
<a href="{{ route('catalogue.generations.index') }}">Back to generation requests</a>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 my-4">
    <h1 class="h2 mb-0">Generation schedules</h1>
    <a class="btn btn-primary" href="{{ route('catalogue.generation-schedules.create') }}">Create schedule</a>
</div>
@include('catalogue.generations.navigation')
<p>Enabled schedules request a new private batch at each interval using the installation's AI provider account. Provider availability, your current permissions and call limits are checked for every run.</p>
<p>If a schedule paused after an error or an uncertain provider outcome, review its last request and the provider's usage before enabling it again. Re-enabling authorizes a new batch; earlier requests remain in your generation history.</p>
@php($timezone = \App\Support\ViewerTime::zone(request()))
<section class="module-card">
    <h2 class="h5">{{ $schedules->total() }} {{ Str::plural('schedule', $schedules->total()) }}</h2>
    @forelse ($schedules as $schedule)
        <article class="border-top pt-3 mt-3">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <h3 class="h4 text-break">{{ $schedule->name }}</h3>
                <span class="badge {{ $schedule->active ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $schedule->active ? 'Enabled' : 'Paused' }}</span>
            </div>
            <p>{{ $schedule->provider_id }} · Every {{ $schedule->interval_hours }} {{ Str::plural('hour', $schedule->interval_hours) }}</p>
            @if ($schedule->active && $schedule->next_run_at)
                <p>Next due: {{ \App\Support\ViewerTime::format($schedule->next_run_at, $timezone) }}</p>
            @endif
            @if ($schedule->error_message)
                <p class="alert alert-warning">{{ $schedule->error_message }}</p>
            @endif
            @if ($schedule->last_generation_id)
                <p><a href="{{ route('catalogue.generations.show', $schedule->last_generation_id) }}">View latest generation request</a></p>
            @endif
            <details class="mb-3">
                <summary>View generation brief</summary>
                <div class="mt-3">@include('catalogue.generations.brief-summary', ['brief' => $schedule->brief])</div>
            </details>
            @php($hasOldInput = old('schedule_id') === $schedule->id)
            <form method="POST" action="{{ route('catalogue.generation-schedules.update', $schedule->id) }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="schedule_id" value="{{ $schedule->id }}">
                <div class="row g-3 align-items-end">
                    <div class="col-md-6">
                        <label for="schedule-name-{{ $schedule->id }}" class="form-label">Schedule name</label>
                        <input id="schedule-name-{{ $schedule->id }}" name="name" class="form-control" maxlength="100" value="{{ $hasOldInput && is_scalar(old('name')) ? old('name') : $schedule->name }}" required>
                    </div>
                    <div class="col-md-3">
                        <label for="schedule-hours-{{ $schedule->id }}" class="form-label">Repeat every (hours)</label>
                        <input id="schedule-hours-{{ $schedule->id }}" name="interval_hours" type="number" class="form-control" min="1" max="168" value="{{ $hasOldInput && is_scalar(old('interval_hours')) ? old('interval_hours') : $schedule->interval_hours }}" required>
                    </div>
                    <div class="col-md-3">
                        <input type="hidden" name="active" value="0">
                        <div class="form-check mb-2">
                            <input id="schedule-active-{{ $schedule->id }}" name="active" type="checkbox" class="form-check-input" value="1" @checked($hasOldInput ? old('active') : $schedule->active)>
                            <label for="schedule-active-{{ $schedule->id }}" class="form-check-label">Enabled</label>
                        </div>
                        <button class="btn btn-outline-primary">Save schedule</button>
                    </div>
                </div>
            </form>
        </article>
    @empty
        <p class="mb-0">You have not created a generation schedule.</p>
    @endforelse
    {{ $schedules->links() }}
</section>
@endsection
