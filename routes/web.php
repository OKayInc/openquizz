<?php

use App\Http\Controllers\EventHostController;
use App\Http\Controllers\FoundationController;
use App\Http\Controllers\SystemUserController;
use App\Http\Middleware\EnsureLocalDiagnostics;
use Illuminate\Support\Facades\Route;

Route::get('/', [FoundationController::class, 'index'])->name('home');
Route::post('/_diagnostics/probe', [FoundationController::class, 'probe'])
    ->middleware([EnsureLocalDiagnostics::class, 'throttle:12,1'])
    ->name('foundation.probe');

require __DIR__.'/identity.php';

Route::middleware(['auth', 'auth.session', 'verified'])->group(function (): void {
    Route::get('/dashboard', [EventHostController::class, 'dashboard'])->name('dashboard');
    Route::post('/events', [EventHostController::class, 'store'])->middleware('throttle:20,1')->name('events.store');
    Route::get('/events/{event}', [EventHostController::class, 'show'])->name('events.show');
    Route::patch('/events/{event}', [EventHostController::class, 'update'])->name('events.update');
    Route::post('/events/{event}/invitations', [EventHostController::class, 'invite'])->middleware('throttle:10,1')->name('events.invite');
    Route::delete('/events/{event}/invitations/{invitation}', [EventHostController::class, 'cancel'])->name('events.invitations.cancel');
    Route::delete('/events/{event}/hosts/{host}', [EventHostController::class, 'remove'])->name('events.hosts.remove');
    Route::post('/invitations/{invitation}/accept', [EventHostController::class, 'accept'])->name('invitations.accept');
    Route::post('/invitations/{invitation}/decline', [EventHostController::class, 'decline'])->name('invitations.decline');

    Route::middleware('can:access-system')->group(function (): void {
        Route::get('/system/users', [SystemUserController::class, 'index'])->name('system.users');
        Route::patch('/system/users/{user}', [SystemUserController::class, 'update'])->name('system.users.update');
    });
});
