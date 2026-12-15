<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CatalogueApiTokenController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.session')->group(function (): void {
    Route::view('/timezone', 'identity.timezone')->name('timezone.edit');
    Route::put('/timezone', [AccountController::class, 'updateTimezone'])->middleware('throttle:20,1')->name('timezone.update');
});

Route::middleware('guest')->group(function (): void {
    Route::view('/register', 'identity.register')->name('register');
    Route::post('/register', [AccountController::class, 'register'])->middleware('throttle:5,1')->name('register.store');
    Route::view('/login', 'identity.login')->name('login');
    Route::post('/login', [AccountController::class, 'login'])->middleware('throttle:10,1')->name('login.store');
    Route::view('/forgot-password', 'identity.forgot-password')->name('password.request');
    Route::post('/forgot-password', [AccountController::class, 'sendResetLink'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', fn (string $token) => view('identity.reset-password', ['token' => $token]))->name('password.reset');
    Route::post('/reset-password', [AccountController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.update');
});

Route::middleware(['auth', 'auth.session'])->group(function (): void {
    Route::post('/logout', [AccountController::class, 'logout'])->name('logout');
    Route::view('/email/verify', 'identity.verify-email')->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [AccountController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify')->whereUuid('id');
    Route::post('/email/verification-notification', [AccountController::class, 'resendVerification'])->middleware('throttle:6,1')->name('verification.send');
    Route::view('/account', 'identity.account')->name('account');
    Route::patch('/account', [AccountController::class, 'updateProfile'])->middleware('throttle:10,1')->name('account.update');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:5,1')->name('account.password');
    Route::middleware('verified')->group(function (): void {
        Route::get('/account/api-tokens', [CatalogueApiTokenController::class, 'index'])->name('account.api-tokens.index');
        Route::post('/account/api-tokens', [CatalogueApiTokenController::class, 'store'])->middleware('throttle:5,1')->name('account.api-tokens.store');
        Route::delete('/account/api-tokens/{token}', [CatalogueApiTokenController::class, 'destroy'])
            ->middleware('throttle:20,1')->whereUuid('token')->name('account.api-tokens.destroy');
    });
});
