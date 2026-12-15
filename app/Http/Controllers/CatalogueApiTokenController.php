<?php

namespace App\Http\Controllers;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiActivity;
use App\Models\CatalogueApiToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class CatalogueApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user()->fresh();

        return response()->view('identity.api-tokens', [
            'tokens' => CatalogueApiToken::query()->where('user_id', $actor->id)->when(Schema::hasColumn('catalogue_api_tokens', 'oauth_grant_id'), fn ($query) => $query->whereNull('oauth_grant_id'))->latest()->paginate(20, ['*'], 'credentials_page'),
            'activities' => CatalogueApiActivity::query()->where('user_id', $actor->id)->with('token')
                ->latest('created_at')->paginate(25, ['*'], 'activity_page'),
            'canIssue' => QuestionCatalogue::canBrowse($actor),
            'scopeLabels' => CatalogueApiTokens::SCOPES,
            'submissionId' => (string) Str::uuid7(),
            'defaultLimit' => max(1, min(120, (int) config('catalogue-api.default_requests_per_minute', 60))),
        ])->withHeaders($this->privateHeaders());
    }

    public function store(Request $request, CatalogueApiTokens $tokens): Response
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'submission_id' => ['required', 'uuid'],
        ]);
        $issued = $tokens->issue($request->user(), $request->only([
            'name', 'scopes', 'submission_id', 'expires_in_days', 'requests_per_minute',
        ]), $data['current_password']);

        // The secret never enters a redirect, flash data, session, database or audit record.
        return response()->view('identity.api-token-created', [
            'token' => $issued->token,
            'plainTextToken' => $issued->plainTextToken,
        ], 201)->withHeaders($this->privateHeaders());
    }

    public function destroy(Request $request, string $token, CatalogueApiTokens $tokens): RedirectResponse
    {
        $credential = CatalogueApiToken::query()->where('user_id', $request->user()->id)->findOrFail($token);
        $tokens->revoke($request->user(), $credential);

        return redirect()->route('account.api-tokens.index')->with('status', 'Integration credential revoked.');
    }

    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache', 'Referrer-Policy' => 'no-referrer'];
    }
}
