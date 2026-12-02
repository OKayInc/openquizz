<?php

use App\Http\Controllers\FoundationController;
use App\Http\Middleware\EnsureLocalDiagnostics;
use Illuminate\Support\Facades\Route;

Route::get('/', [FoundationController::class, 'index'])->name('home');
Route::post('/_diagnostics/probe', [FoundationController::class, 'probe'])
    ->middleware([EnsureLocalDiagnostics::class, 'throttle:12,1'])
    ->name('foundation.probe');
