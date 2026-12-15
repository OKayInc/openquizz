<?php

use App\Http\Controllers\Api\V1\CatalogueDiscoveryController;
use App\Http\Controllers\Api\V1\CatalogueImportController;
use App\Http\Controllers\Api\V1\CatalogueQuestionController;
use App\Http\Middleware\RequireCatalogueApiScope;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/capabilities', [CatalogueDiscoveryController::class, 'capabilities'])->name('capabilities');
    Route::get('/question-types', [CatalogueDiscoveryController::class, 'questionTypes'])->name('question-types');
    Route::get('/providers', [CatalogueDiscoveryController::class, 'providers'])->name('providers');
    Route::get('/categories', [CatalogueDiscoveryController::class, 'categories'])
        ->middleware(RequireCatalogueApiScope::class.':catalogue:read')->name('categories');

    Route::prefix('catalogue/questions')->name('catalogue.questions.')->group(function (): void {
        Route::get('/', [CatalogueQuestionController::class, 'index'])
            ->middleware(RequireCatalogueApiScope::class.':catalogue:read')->name('index');
        Route::post('/', [CatalogueQuestionController::class, 'store'])
            ->middleware(RequireCatalogueApiScope::class.':catalogue:write')->name('store');
        Route::get('/{version}', [CatalogueQuestionController::class, 'show'])->whereUuid('version')
            ->middleware(RequireCatalogueApiScope::class.':catalogue:read')->name('show');
        Route::post('/{version}/revisions', [CatalogueQuestionController::class, 'revise'])->whereUuid('version')
            ->middleware(RequireCatalogueApiScope::class.':catalogue:write')->name('revise');
        Route::post('/{version}/submit-for-review', [CatalogueQuestionController::class, 'submitForReview'])->whereUuid('version')
            ->middleware(RequireCatalogueApiScope::class.':catalogue:write')->name('submit-for-review');
        Route::get('/{version}/media/{media}', [CatalogueQuestionController::class, 'media'])->whereUuid(['version', 'media'])
            ->middleware(RequireCatalogueApiScope::class.':catalogue:read')->name('media');
        Route::get('/{version}/statistics', [CatalogueQuestionController::class, 'statistics'])->whereUuid('version')
            ->middleware(RequireCatalogueApiScope::class.':statistics:read')->name('statistics');
    });

    Route::prefix('imports')->name('imports.')->group(function (): void {
        Route::get('/', [CatalogueImportController::class, 'index'])
            ->middleware(RequireCatalogueApiScope::class.':imports:read')->name('index');
        Route::post('/', [CatalogueImportController::class, 'store'])
            ->middleware(RequireCatalogueApiScope::class.':imports:write')->name('store');
        Route::get('/{batch}', [CatalogueImportController::class, 'show'])->whereUuid('batch')
            ->middleware(RequireCatalogueApiScope::class.':imports:read')->name('show');
        Route::get('/{batch}/items', [CatalogueImportController::class, 'items'])->whereUuid('batch')
            ->middleware(RequireCatalogueApiScope::class.':imports:read')->name('items.index');
        Route::get('/{batch}/items/{item}', [CatalogueImportController::class, 'item'])->whereUuid(['batch', 'item'])
            ->middleware(RequireCatalogueApiScope::class.':imports:read')->name('items.show');
        Route::post('/{batch}/resume', [CatalogueImportController::class, 'resume'])->whereUuid('batch')
            ->middleware(RequireCatalogueApiScope::class.':imports:write')->name('resume');
        Route::post('/{batch}/items/{item}/promote', [CatalogueImportController::class, 'promote'])->whereUuid(['batch', 'item'])
            ->middleware(RequireCatalogueApiScope::class.':imports:write')->name('items.promote');
        Route::post('/{batch}/items/{item}/reject', [CatalogueImportController::class, 'reject'])->whereUuid(['batch', 'item'])
            ->middleware(RequireCatalogueApiScope::class.':imports:write')->name('items.reject');
    });

    require __DIR__.'/api_catalogue_actions.php';
    require __DIR__.'/api_generation.php';
});
