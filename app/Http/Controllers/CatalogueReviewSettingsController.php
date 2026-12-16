<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueReviewSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CatalogueReviewSettingsController extends Controller
{
    public function index(Request $request, CatalogueReviewSettings $settings): Response
    {
        Gate::forUser($request->user())->authorize('access-system');

        return response()->view('catalogue.reviews.providers', [
            'providers' => $settings->descriptors($request->user()),
        ])->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function update(Request $request, string $provider, CatalogueReviewSettings $settings): RedirectResponse
    {
        Gate::forUser($request->user())->authorize('access-system');
        $settings->update($request->user(), $provider, $request->only([
            'enabled', 'api_key', 'clear_key', 'model', 'image_model', 'web_search_enabled',
            'max_output_tokens', 'daily_request_limit', 'author_daily_request_limit', 'max_active_requests',
        ]));

        return redirect()->route('catalogue.review-providers.index')->with('status', 'AI review provider settings updated.');
    }
}
