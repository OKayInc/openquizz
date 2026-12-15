<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueAiSettings;
use App\Http\Support\CatalogueGenerationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CatalogueAiSettingsController extends Controller
{
    public function index(Request $request, CatalogueAiSettings $settings): Response
    {
        Gate::forUser($request->user())->authorize('access-system');

        return response()->view('catalogue.generations.providers', [
            'providers' => $settings->descriptors($request->user()),
        ])->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function update(Request $request, string $provider, CatalogueAiSettings $settings): RedirectResponse
    {
        Gate::forUser($request->user())->authorize('access-system');
        $settings->update($request->user(), $provider, $request->only(CatalogueGenerationRequest::SETTINGS_FIELDS));

        return redirect()->route('catalogue.ai-providers.index')->with('status', 'AI provider settings updated.');
    }
}
