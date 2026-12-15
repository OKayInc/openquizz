<?php

use App\Http\Controllers\CatalogueAiSettingsController;
use App\Http\Controllers\CatalogueGenerationController;
use Illuminate\Support\Facades\Route;

Route::prefix('/catalogue/generations')->name('catalogue.generations.')->controller(CatalogueGenerationController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
    Route::get('/{generation}', 'show')->whereUuid('generation')->name('show');
    Route::post('/{generation}/resume', 'resume')->whereUuid('generation')->middleware('throttle:10,1')->name('resume');
    Route::post('/{generation}/cancel', 'cancel')->whereUuid('generation')->middleware('throttle:20,1')->name('cancel');
});

Route::prefix('/catalogue/generation-schedules')->name('catalogue.generation-schedules.')->controller(CatalogueGenerationController::class)->group(function (): void {
    Route::get('/', 'schedules')->name('index');
    Route::get('/create', 'createSchedule')->name('create');
    Route::post('/', 'storeSchedule')->middleware('throttle:10,1')->name('store');
    Route::patch('/{schedule}', 'updateSchedule')->whereUuid('schedule')->middleware('throttle:20,1')->name('update');
});

Route::middleware('can:access-system')->prefix('/catalogue/ai-providers')->name('catalogue.ai-providers.')
    ->controller(CatalogueAiSettingsController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('/{provider}', 'update')->where('provider', '[a-z][a-z0-9_-]{0,49}')
            ->middleware('throttle:10,1')->name('update');
    });
