<?php

use App\Http\Controllers\Api\V1\CatalogueActionsController;
use App\Http\Middleware\RequireCatalogueApiScope;
use Illuminate\Support\Facades\Route;

Route::post('/duplicates', [CatalogueActionsController::class, 'duplicates'])
    ->middleware(RequireCatalogueApiScope::class.':catalogue:read')->name('duplicates');
Route::prefix('review-requests')->name('review-requests.')
    ->middleware(RequireCatalogueApiScope::class.':reviews:request')->group(function (): void {
        Route::get('/', [CatalogueActionsController::class, 'reviews'])->name('index');
        Route::post('/', [CatalogueActionsController::class, 'requestReview'])->name('store');
        Route::get('/{review}', [CatalogueActionsController::class, 'review'])->whereUuid('review')->name('show');
    });
