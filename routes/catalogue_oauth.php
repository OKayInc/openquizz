<?php

use App\Http\Controllers\CatalogueOAuthController;
use App\Http\Middleware\CatalogueOAuthResponse;
use Illuminate\Support\Facades\Route;

Route::middleware([CatalogueOAuthResponse::class, 'throttle:120,1'])->group(function (): void {
    Route::get('/.well-known/oauth-authorization-server', [CatalogueOAuthController::class, 'metadata'])->name('catalogue.oauth.metadata');
    Route::get('/.well-known/oauth-protected-resource/mcp/catalogue', [CatalogueOAuthController::class, 'resourceMetadata'])->name('catalogue.oauth.resource');
    Route::get('/.well-known/oauth-protected-resource', [CatalogueOAuthController::class, 'resourceMetadata']);
    Route::post('/oauth/catalogue/token', [CatalogueOAuthController::class, 'token'])->middleware('throttle:30,1')->name('catalogue.oauth.token');
    Route::post('/oauth/catalogue/revoke', [CatalogueOAuthController::class, 'revoke'])->middleware('throttle:30,1')->name('catalogue.oauth.revoke');
});

Route::middleware(['web', CatalogueOAuthResponse::class, 'auth', 'auth.session', 'verified'])->group(function (): void {
    Route::get('/oauth/catalogue/authorize', [CatalogueOAuthController::class, 'authorize'])->middleware('throttle:20,1')->name('catalogue.oauth.authorize');
    Route::post('/oauth/catalogue/authorize', [CatalogueOAuthController::class, 'consent'])->middleware('throttle:20,1')->name('catalogue.oauth.consent');
    Route::get('/account/integrations', [CatalogueOAuthController::class, 'grants'])->name('account.integrations.index');
    Route::delete('/account/integrations/{grant}', [CatalogueOAuthController::class, 'revokeGrant'])->whereUuid('grant')->middleware('throttle:20,1')->name('account.integrations.destroy');
    Route::middleware('can:access-system')->group(function (): void {
        Route::get('/system/mcp-clients', [CatalogueOAuthController::class, 'clients'])->name('system.mcp-clients.index');
        Route::post('/system/mcp-clients', [CatalogueOAuthController::class, 'createClient'])->middleware('throttle:5,1')->name('system.mcp-clients.store');
        Route::delete('/system/mcp-clients/{client}', [CatalogueOAuthController::class, 'revokeClient'])->whereUuid('client')->middleware('throttle:20,1')->name('system.mcp-clients.destroy');
    });
});
