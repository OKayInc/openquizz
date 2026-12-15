<?php

use App\Http\Controllers\CatalogueController;
use App\Http\Controllers\CatalogueEditorController;
use Illuminate\Support\Facades\Route;

Route::name('catalogue.')->controller(CatalogueEditorController::class)->group(function (): void {
    Route::get('/catalogue/questions/create', 'create')->name('questions.create');
    Route::post('/catalogue/questions', 'store')->middleware('throttle:30,1')->name('questions.store');
    Route::get('/catalogue/translations', 'translations')->middleware('throttle:60,1')->name('translations');
    Route::post('/catalogue/bulk', 'bulk')->middleware('throttle:10,1')->name('bulk');
    Route::get('/catalogue/{version}/edit', 'edit')->whereUuid('version')->name('questions.edit');
    Route::put('/catalogue/{version}', 'update')->whereUuid('version')->middleware('throttle:30,1')->name('questions.update');
    Route::post('/catalogue/{version}/duplicate', 'duplicate')->whereUuid('version')->middleware('throttle:20,1')->name('questions.duplicate');
    Route::post('/catalogue/{version}/retire', 'retire')->whereUuid('version')->middleware('throttle:30,1')->name('questions.retire');
});

Route::name('catalogue.')->controller(CatalogueController::class)->group(function (): void {
    Route::get('/catalogue', 'index')->name('index');
    Route::get('/catalogue/{version}', 'show')->whereUuid('version')->name('show');
    Route::get('/catalogue/{version}/media/{image}', 'media')->whereUuid(['version', 'image'])->name('media');
    Route::post('/catalogue/{version}/import', 'import')->whereUuid('version')->middleware('throttle:20,1')->name('import');
    Route::patch('/catalogue/{version}', 'moderate')->whereUuid('version')->middleware('throttle:30,1')->name('moderate');
    Route::get('/events/{event}/questions/{question}/catalogue', 'create')->whereUuid(['event', 'question'])->name('create');
    Route::post('/events/{event}/questions/{question}/catalogue', 'store')->whereUuid(['event', 'question'])->middleware('throttle:20,1')->name('store');
});
