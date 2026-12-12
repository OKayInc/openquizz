<?php

use App\Http\Controllers\CatalogueController;
use Illuminate\Support\Facades\Route;

Route::name('catalogue.')->controller(CatalogueController::class)->group(function (): void {
    Route::get('/catalogue', 'index')->name('index');
    Route::get('/catalogue/{version}', 'show')->whereUuid('version')->name('show');
    Route::get('/catalogue/{version}/media/{image}', 'media')->whereUuid(['version', 'image'])->name('media');
    Route::post('/catalogue/{version}/import', 'import')->whereUuid('version')->middleware('throttle:20,1')->name('import');
    Route::patch('/catalogue/{version}', 'moderate')->whereUuid('version')->middleware('throttle:30,1')->name('moderate');
    Route::get('/events/{event}/questions/{question}/catalogue', 'create')->whereUuid(['event', 'question'])->name('create');
    Route::post('/events/{event}/questions/{question}/catalogue', 'store')->whereUuid(['event', 'question'])->middleware('throttle:20,1')->name('store');
});
