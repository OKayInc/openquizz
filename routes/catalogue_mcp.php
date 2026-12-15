<?php

use App\Http\Middleware\AuthenticateCatalogueApi;
use App\Http\Middleware\CatalogueMcpResponse;
use App\Mcp\CatalogueServer;
use Illuminate\Support\Facades\Route;

// Outside web/API groups: no session authentication or API error-body rewriting.
Route::middleware([CatalogueMcpResponse::class, AuthenticateCatalogueApi::class])->group(function (): void {
    Route::any('/mcp/catalogue', [CatalogueServer::class, 'handle'])->name('catalogue.mcp');
});
