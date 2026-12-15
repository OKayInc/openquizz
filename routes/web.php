<?php

use App\Http\Controllers\CategoryStatisticsController;
use App\Http\Controllers\EventCheckInController;
use App\Http\Controllers\EventHostController;
use App\Http\Controllers\EventParticipantController;
use App\Http\Controllers\EventPublicationController;
use App\Http\Controllers\EventQuestionCategoryController;
use App\Http\Controllers\EventQuestionController;
use App\Http\Controllers\EventQuestionMediaController;
use App\Http\Controllers\EventQuestionReuseController;
use App\Http\Controllers\EventSettingsController;
use App\Http\Controllers\EventTeamController;
use App\Http\Controllers\FoundationController;
use App\Http\Controllers\LiveGameController;
use App\Http\Controllers\ParticipantEntryController;
use App\Http\Controllers\ParticipantInvitationController;
use App\Http\Controllers\ParticipantLobbyController;
use App\Http\Controllers\ParticipantRegistrationController;
use App\Http\Controllers\ParticipantStatisticsController;
use App\Http\Controllers\ParticipantTeamController;
use App\Http\Controllers\SystemUserController;
use App\Http\Middleware\EnsureLocalDiagnostics;
use App\Http\Middleware\RequireUserTimezone;
use Illuminate\Support\Facades\Route;

Route::get('/', [FoundationController::class, 'index'])->name('home');
Route::post('/_diagnostics/probe', [FoundationController::class, 'probe'])
    ->middleware([EnsureLocalDiagnostics::class, 'throttle:12,1'])
    ->name('foundation.probe');

require __DIR__.'/identity.php';

Route::get('/join', [ParticipantRegistrationController::class, 'index'])->middleware(RequireUserTimezone::class)->name('participants.index');
Route::get('/join/{event}', [ParticipantRegistrationController::class, 'show'])->middleware(RequireUserTimezone::class)->whereUuid('event')->name('participants.show');
Route::get('/join/{event}/register', [ParticipantRegistrationController::class, 'form'])->middleware(['auth', 'auth.session', RequireUserTimezone::class])->whereUuid('event')->name('participants.form');
Route::middleware(['auth', 'auth.session', RequireUserTimezone::class])->group(function (): void {
    Route::get('/join/{event}/enter', [ParticipantEntryController::class, 'enter'])->whereUuid('event')->name('participants.entry');
    Route::get('/join/{event}/team/{token}', [ParticipantEntryController::class, 'team'])
        ->whereUuid('event')->where('token', '[a-f0-9]{64}')->name('participants.teams.link');
});
Route::middleware(['auth', 'auth.session', 'verified', RequireUserTimezone::class, 'throttle:8,1'])->group(function (): void {
    Route::post('/join/{event}/register', [ParticipantRegistrationController::class, 'store'])->whereUuid('event')->name('participants.store');
    Route::delete('/join/{event}/register', [ParticipantRegistrationController::class, 'destroy'])->whereUuid('event')->name('participants.destroy');
});

Route::middleware(['auth', 'auth.session', 'verified', RequireUserTimezone::class])->group(function (): void {
    Route::get('/join/{event}/lobby', [ParticipantLobbyController::class, 'show'])->whereUuid('event')->name('participants.lobby');
    Route::get('/join/{event}/lobby/state', [ParticipantLobbyController::class, 'snapshot'])
        ->whereUuid('event')->middleware('throttle:120,1')->name('participants.lobby.snapshot');
    Route::prefix('/join/{event}')->whereUuid('event')->middleware('throttle:30,1')->group(function (): void {
        Route::post('/check-in', [ParticipantLobbyController::class, 'checkIn'])->name('participants.check-in');
        Route::post('/teams', [ParticipantTeamController::class, 'store'])->name('participants.teams.store');
        Route::post('/teams/join', [ParticipantTeamController::class, 'join'])->name('participants.teams.join');
        Route::delete('/teams/membership', [ParticipantTeamController::class, 'leave'])->name('participants.teams.leave');
        Route::patch('/teams/{team}/link', [ParticipantTeamController::class, 'rotate'])->whereUuid('team')->name('participants.teams.rotate');
    });
    Route::get('/participant-invitations/{invitation}', [ParticipantInvitationController::class, 'show'])
        ->middleware('signed')->whereUuid('invitation')->name('participant-invitations.show');
    Route::post('/participant-invitations/{invitation}', [ParticipantInvitationController::class, 'accept'])
        ->middleware(['signed', 'throttle:8,1'])->whereUuid('invitation')->name('participant-invitations.accept');
    Route::get('/events/{event}/game', [LiveGameController::class, 'show'])->whereUuid('event')->name('game.show');
    Route::get('/events/{event}/game/state', [LiveGameController::class, 'state'])->whereUuid('event')->middleware('throttle:120,1')->name('game.state');
    Route::post('/events/{event}/game/play', [LiveGameController::class, 'play'])->whereUuid('event')->middleware('throttle:180,1')->name('game.play');
    Route::post('/events/{event}/game/command', [LiveGameController::class, 'command'])->whereUuid('event')->middleware('throttle:180,1')->name('game.command');
    Route::get('/events/{event}/game/round/{round}/{kind}/{asset}', [LiveGameController::class, 'media'])->whereUuid(['event', 'round', 'asset'])->middleware('throttle:120,1')->name('game.media');
    require __DIR__.'/catalogue.php';
    require __DIR__.'/catalogue_generation.php';

    Route::get('/statistics', [ParticipantStatisticsController::class, 'index'])->name('statistics.index');
    Route::get('/events/{event}/statistics', [CategoryStatisticsController::class, 'event'])
        ->whereUuid('event')->name('events.statistics');
    Route::get('/dashboard', [EventHostController::class, 'dashboard'])->name('dashboard');
    Route::post('/events', [EventHostController::class, 'store'])->middleware('throttle:20,1')->name('events.store');
    Route::get('/events/{event}', [EventHostController::class, 'show'])->name('events.show')->whereUuid('event');
    Route::patch('/events/{event}', [EventHostController::class, 'update'])->name('events.update')->whereUuid('event');
    Route::get('/events/{event}/settings', [EventSettingsController::class, 'edit'])->name('events.settings.edit')->whereUuid('event');
    Route::patch('/events/{event}/settings', [EventSettingsController::class, 'update'])->name('events.settings.update')->whereUuid('event');
    Route::get('/events/{event}/publication', [EventPublicationController::class, 'review'])->whereUuid('event')->name('events.publication.review');
    Route::patch('/events/{event}/publication', [EventPublicationController::class, 'change'])->whereUuid('event')->name('events.publication.change');
    Route::get('/events/{event}/preview', [EventPublicationController::class, 'preview'])->whereUuid('event')->name('events.preview');
    Route::post('/events/{event}/invitations', [EventHostController::class, 'invite'])->middleware('throttle:10,1')->name('events.invite')->whereUuid('event');
    Route::delete('/events/{event}/invitations/{invitation}', [EventHostController::class, 'cancel'])->name('events.invitations.cancel')->whereUuid(['event', 'invitation']);
    Route::delete('/events/{event}/hosts/{host}', [EventHostController::class, 'remove'])->name('events.hosts.remove')->whereUuid(['event', 'host']);
    Route::post('/invitations/{invitation}/accept', [EventHostController::class, 'accept'])->name('invitations.accept')->whereUuid('invitation');
    Route::post('/invitations/{invitation}/decline', [EventHostController::class, 'decline'])->name('invitations.decline')->whereUuid('invitation');

    Route::prefix('/events/{event}')->whereUuid('event')->name('events.')->group(function (): void {
        Route::patch('/check-in', [EventCheckInController::class, 'update'])->name('check-in.update');
        Route::patch('/registrations/{registration}/check-in', [EventCheckInController::class, 'mark'])->whereUuid('registration')->name('registrations.check-in');
        Route::patch('/registrations/{registration}/team', [EventTeamController::class, 'assign'])->whereUuid('registration')->name('registrations.team');
        Route::post('/registrations/{registration}/team', [EventTeamController::class, 'createAndAssign'])
            ->whereUuid('registration')->middleware('throttle:20,1')->name('registrations.team.create');
        Route::post('/teams', [EventTeamController::class, 'store'])->middleware('throttle:20,1')->name('teams.store');
        Route::patch('/teams/{team}/captain', [EventTeamController::class, 'captain'])->whereUuid('team')->name('teams.captain');
        Route::patch('/teams/{team}', [EventTeamController::class, 'update'])->whereUuid('team')->name('teams.update');
        Route::delete('/teams/{team}', [EventTeamController::class, 'destroy'])->whereUuid('team')->name('teams.destroy');
        Route::patch('/teams/{team}/link', [EventTeamController::class, 'rotate'])->whereUuid('team')->name('teams.rotate');
        Route::post('/participant-invitations', [ParticipantInvitationController::class, 'store'])
            ->middleware('throttle:10,1')->name('participant-invitations.store');
        Route::delete('/participant-invitations/{invitation}', [ParticipantInvitationController::class, 'destroy'])
            ->whereUuid('invitation')->name('participant-invitations.destroy');
        Route::get('/registrations/clear', [EventParticipantController::class, 'confirmClear'])->name('registrations.confirm-clear');
        Route::delete('/registrations', [EventParticipantController::class, 'clear'])->name('registrations.clear');
        Route::delete('/registrations/{registration}', [EventParticipantController::class, 'destroy'])->whereUuid('registration')->name('registrations.destroy');
        Route::get('/questions', [EventQuestionController::class, 'index'])->name('questions.index');
        Route::get('/questions/create', [EventQuestionController::class, 'create'])->name('questions.create');
        Route::post('/questions', [EventQuestionController::class, 'store'])->name('questions.store');
        Route::post('/questions/copy', [EventQuestionReuseController::class, 'copy'])->middleware('throttle:10,1')->name('questions.copy');
        Route::patch('/questions/{question}/position', [EventQuestionReuseController::class, 'move'])->whereUuid('question')->name('questions.move');
        Route::get('/questions/{question}/edit', [EventQuestionController::class, 'edit'])->whereUuid('question')->name('questions.edit');
        Route::patch('/questions/{question}', [EventQuestionController::class, 'update'])->whereUuid('question')->name('questions.update');
        Route::delete('/questions/{question}', [EventQuestionController::class, 'destroy'])->whereUuid('question')->name('questions.destroy');
        Route::get('/questions/{question}/images/{image}', [EventQuestionMediaController::class, 'prompt'])->whereUuid(['question', 'image'])->name('questions.images.show');
        Route::patch('/questions/{question}/images/{image}', [EventQuestionMediaController::class, 'move'])->whereUuid(['question', 'image'])->name('questions.images.move');
        Route::delete('/questions/{question}/images/{image}', [EventQuestionMediaController::class, 'destroy'])->whereUuid(['question', 'image'])->name('questions.images.destroy');
        Route::get('/questions/{question}/options/{option}/image', [EventQuestionMediaController::class, 'option'])->whereUuid(['question', 'option'])->name('questions.options.image');
        Route::post('/question-categories', [EventQuestionCategoryController::class, 'store'])->name('question-categories.store');
        Route::patch('/question-categories/{category}', [EventQuestionCategoryController::class, 'update'])->whereUuid('category')->name('question-categories.update');
        Route::delete('/question-categories/{category}', [EventQuestionCategoryController::class, 'destroy'])->whereUuid('category')->name('question-categories.destroy');
    });

    Route::middleware('can:access-system')->group(function (): void {
        Route::get('/system/statistics', [CategoryStatisticsController::class, 'system'])->name('system.statistics');
        Route::get('/system/users', [SystemUserController::class, 'index'])->name('system.users');
        Route::patch('/system/users/{user}', [SystemUserController::class, 'update'])->name('system.users.update')->whereUuid('user');
    });
});
