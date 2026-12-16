<?php

use App\Http\Controllers\CatalogueReviewController;
use App\Http\Controllers\CatalogueReviewSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('/catalogue/reviews')->name('catalogue.reviews.')->controller(CatalogueReviewController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
    Route::get('/{review}', 'show')->whereUuid('review')->name('show');
    Route::post('/{review}/start', 'start')->whereUuid('review')->middleware('throttle:10,1')->name('start');
    Route::post('/{review}/cancel', 'cancel')->whereUuid('review')->middleware('throttle:20,1')->name('cancel');
    Route::get('/{review}/edit', 'edit')->whereUuid('review')->name('edit');
    Route::post('/{review}/accept', 'accept')->whereUuid('review')->middleware('throttle:20,1')->name('accept');
    Route::post('/{review}/reject', 'reject')->whereUuid('review')->middleware('throttle:20,1')->name('reject');
    Route::post('/{review}/graphic', 'generateGraphic')->whereUuid('review')->middleware('throttle:10,1')->name('generate-graphic');
    Route::get('/{review}/graphic', 'graphic')->whereUuid('review')->name('graphic');
});

Route::middleware('can:access-system')->prefix('/catalogue/review-providers')->name('catalogue.review-providers.')
    ->controller(CatalogueReviewSettingsController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('/{provider}', 'update')->where('provider', '[a-z][a-z0-9_-]{0,49}')
            ->middleware('throttle:10,1')->name('update');
    });
