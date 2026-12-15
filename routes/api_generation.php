<?php

use App\Http\Controllers\Api\V1\CatalogueGenerationController;
use App\Http\Middleware\RequireCatalogueApiScope;
use Illuminate\Support\Facades\Route;

Route::prefix('generations')->name('generations.')->controller(CatalogueGenerationController::class)->group(function (): void {
    Route::get('/', 'index')->middleware(RequireCatalogueApiScope::class.':generation:read')->name('index');
    Route::post('/', 'store')->middleware(RequireCatalogueApiScope::class.':generation:write')->name('store');
    Route::post('/external', 'submitExternal')->middleware(RequireCatalogueApiScope::class.':imports:write')->name('external');
    Route::get('/{generation}', 'show')->whereUuid('generation')->middleware(RequireCatalogueApiScope::class.':generation:read')->name('show');
    Route::post('/{generation}/resume', 'resume')->whereUuid('generation')->middleware(RequireCatalogueApiScope::class.':generation:write')->name('resume');
    Route::post('/{generation}/cancel', 'cancel')->whereUuid('generation')->middleware(RequireCatalogueApiScope::class.':generation:write')->name('cancel');
});

Route::prefix('generation-schedules')->name('generation-schedules.')->controller(CatalogueGenerationController::class)->group(function (): void {
    Route::get('/', 'scheduleIndex')->middleware(RequireCatalogueApiScope::class.':generation:read')->name('index');
    Route::post('/', 'scheduleStore')->middleware(RequireCatalogueApiScope::class.':generation:write')->name('store');
    Route::get('/{schedule}', 'scheduleShow')->whereUuid('schedule')->middleware(RequireCatalogueApiScope::class.':generation:read')->name('show');
    Route::patch('/{schedule}', 'scheduleUpdate')->whereUuid('schedule')->middleware(RequireCatalogueApiScope::class.':generation:write')->name('update');
});
