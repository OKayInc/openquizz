<?php

namespace App\Http\Controllers;

use App\Jobs\RunInfrastructureProbe;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FoundationController extends Controller
{
    public function index(): View
    {
        $diagnostics = app()->environment('local') && config('trivia.diagnostics_enabled');

        return view('foundation', [
            'diagnostics' => $diagnostics,
            'realtime' => $diagnostics ? [
                ...config('trivia.reverb_public'),
                'probeId' => (string) Str::uuid(),
                'endpoint' => route('foundation.probe', absolute: false),
            ] : null,
        ]);
    }

    public function probe(Request $request): JsonResponse
    {
        $input = $request->validate(['probe_id' => ['required', 'uuid']]);
        RunInfrastructureProbe::dispatch($input['probe_id']);

        return response()->json(['queued' => true, 'probe_id' => $input['probe_id']], 202);
    }
}
