@extends('layouts.account')
@section('title', 'Invitation required')
@section('content')
<section class="module-card">
    <h1 class="h2 mb-3">An invitation is required</h1>
    <p>Ask the event host to send a participant invitation to your verified email address. Open that invitation to register for the event.</p>
    <p>An event or team join link does not replace an email invitation.</p>
    <a class="btn btn-primary" href="{{ route('dashboard') }}">Go to my dashboard</a>
</section>
@endsection
