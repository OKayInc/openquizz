<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueProviderSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CatalogueProviderController extends Controller
{
    public function index(Request $request, CatalogueProviderSettings $settings): Response
    {
        Gate::forUser($request->user())->authorize('access-system');

        return response()->view('catalogue.providers', [
            'providers' => $settings->descriptors($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $provider, CatalogueProviderSettings $settings): RedirectResponse
    {
        Gate::forUser($request->user())->authorize('access-system');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'max_batch_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_file_kib' => ['sometimes', 'integer', 'min:1', 'max:2048'],
        ]);
        $settings->update($request->user(), $provider, $data);

        return redirect()->route('catalogue.providers.index')->with('status', 'Provider settings updated.');
    }
}
