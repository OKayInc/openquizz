<?php

use App\Http\Controllers\CatalogueController;
use App\Http\Controllers\CatalogueEditorController;
use App\Http\Controllers\CatalogueImportController;
use App\Http\Controllers\CatalogueProviderController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/catalogue_reviews.php';

Route::name('catalogue.imports.')->controller(CatalogueImportController::class)->group(function (): void {
    Route::get('/catalogue/imports', 'index')->name('index');
    Route::get('/catalogue/imports/create', 'create')->name('create');
    Route::get('/catalogue/imports/templates/{provider}', 'template')->where('provider', '[a-z][a-z0-9_-]{0,49}')->name('templates');
    Route::post('/catalogue/imports/file', 'storeFile')->middleware('throttle:10,1')->name('store-file');
    Route::post('/catalogue/imports/opentdb', 'storeOpenTdb')->middleware('throttle:10,1')->name('store-opentdb');
    Route::get('/catalogue/imports/{batch}', 'show')->whereUuid('batch')->name('show');
    Route::get('/catalogue/imports/{batch}/items/{item}', 'item')->whereUuid(['batch', 'item'])->name('items.show');
    Route::post('/catalogue/imports/{batch}/resume', 'resume')->whereUuid('batch')->middleware('throttle:10,1')->name('resume');
    Route::post('/catalogue/imports/{batch}/actions', 'action')->whereUuid('batch')->middleware('throttle:20,1')->name('actions');
});

Route::middleware('can:access-system')->name('catalogue.providers.')->controller(CatalogueProviderController::class)->group(function (): void {
    Route::get('/catalogue/providers', 'index')->name('index');
    Route::put('/catalogue/providers/{provider}', 'update')->where('provider', '[a-z][a-z0-9_-]{0,49}')->middleware('throttle:20,1')->name('update');
});

Route::name('catalogue.')->controller(CatalogueEditorController::class)->group(function (): void {
    Route::get('/catalogue/questions/create', 'create')->name('questions.create');
    Route::post('/catalogue/questions', 'store')->middleware('throttle:30,1')->name('questions.store');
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
