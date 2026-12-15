<?php

namespace App\Http\Controllers;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Identity\CatalogueOAuth;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueOAuthClient;
use App\Models\CatalogueOAuthGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

final class CatalogueOAuthController extends Controller
{
    public function metadata(): JsonResponse
    {
        $issuer = CatalogueOAuth::issuer();

        return response()->json([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/catalogue/authorize',
            'token_endpoint' => $issuer.'/oauth/catalogue/token',
            'revocation_endpoint' => $issuer.'/oauth/catalogue/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'scopes_supported' => array_keys(CatalogueApiTokens::SCOPES),
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function resourceMetadata(): JsonResponse
    {
        return response()->json([
            'resource' => CatalogueOAuth::resource(),
            'authorization_servers' => [CatalogueOAuth::issuer()],
            // Minimal connection scope; individual tools advertise and challenge for additional scopes.
            'scopes_supported' => ['catalogue:read'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'OpenQuizz catalogue',
        ]);
    }

    public function authorize(Request $request, CatalogueOAuth $oauth): Response
    {
        $actor = $request->user()->fresh();
        abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);
        $authorization = $oauth->authorization($request->query());
        $intent = (string) Str::uuid7();
        $pending = $request->session()->get('catalogue_oauth_requests', []);
        $pending = is_array($pending) ? array_filter($pending, fn ($entry): bool => is_array($entry) && ($entry['created_at'] ?? 0) > now()->subMinutes(10)->timestamp) : [];
        $pending = array_slice($pending, -9, null, true);
        $pending[$intent] = ['request' => $authorization['request'], 'user_id' => $actor->id, 'created_at' => now()->timestamp];
        $request->session()->put('catalogue_oauth_requests', $pending);

        return response()->view('identity.mcp-consent', [
            'client' => $authorization['client'], 'scopes' => $authorization['scopes'],
            'scopeLabels' => CatalogueApiTokens::SCOPES, 'intent' => $intent,
        ]);
    }

    public function consent(Request $request, CatalogueOAuth $oauth): RedirectResponse
    {
        $data = $request->validate(['intent' => ['required', 'uuid'], 'decision' => ['required', 'in:approve,deny']]);
        $entry = $request->session()->pull('catalogue_oauth_requests.'.$data['intent']);
        abort_unless(is_array($entry) && ($entry['user_id'] ?? '') === $request->user()->id
            && ($entry['created_at'] ?? 0) > now()->subMinutes(10)->timestamp, 400, 'This consent request expired. Restart the connection.');
        $authorization = $oauth->authorization($entry['request']);
        $parameters = ['state' => $authorization['request']['state'], 'iss' => CatalogueOAuth::issuer()];
        if ($data['decision'] === 'approve') {
            $parameters['code'] = $oauth->approve($request->user(), $authorization['request']);
        } else {
            $parameters['error'] = 'access_denied';
        }
        $uri = $authorization['request']['redirect_uri'];

        return redirect()->away($uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
    }

    public function token(Request $request, CatalogueOAuth $oauth): JsonResponse
    {
        $client = $this->client($request, $oauth);
        if ($client === null) {
            return response()->json(['error' => 'invalid_client'], 401, ['WWW-Authenticate' => 'Basic realm="catalogue-oauth"']);
        }
        if (! $this->validTokenRequest($request)) {
            return response()->json(['error' => 'invalid_request'], 400);
        }
        $result = $oauth->exchange($client, $request->only(['grant_type', 'code', 'redirect_uri', 'code_verifier', 'refresh_token', 'resource', 'scope']));

        return response()->json($result, isset($result['error']) ? 400 : 200);
    }

    public function revoke(Request $request, CatalogueOAuth $oauth): BaseResponse
    {
        $client = $this->client($request, $oauth);
        if ($client === null) {
            return response()->json(['error' => 'invalid_client'], 401, ['WWW-Authenticate' => 'Basic realm="catalogue-oauth"']);
        }
        $token = $request->input('token');
        if (! is_string($token) || strlen($token) > 200) {
            return response()->json(['error' => 'invalid_request'], 400);
        }
        $oauth->revokePresentedToken($client, $token);

        return response('', 200);
    }

    public function clients(): Response
    {
        return response()->view('identity.mcp-clients', [
            'clients' => CatalogueOAuthClient::query()->latest()->paginate(20),
            'scopeLabels' => CatalogueApiTokens::SCOPES,
            'submissionId' => (string) Str::uuid7(), 'resource' => CatalogueOAuth::resource(),
        ]);
    }

    public function createClient(Request $request, CatalogueOAuth $oauth): Response
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024'], 'redirect_uris' => ['required', 'string', 'max:10000']]);
        $input = $request->only(['name', 'scopes', 'submission_id']);
        $input['redirect_uris'] = array_values(array_filter(array_map('trim', preg_split('/\R/', $data['redirect_uris']))));
        $created = $oauth->createClient($request->user(), $input, $data['current_password']);

        return response()->view('identity.mcp-client-created', $created + ['resource' => CatalogueOAuth::resource()], 201);
    }

    public function revokeClient(Request $request, string $client, CatalogueOAuth $oauth): RedirectResponse
    {
        $oauth->revokeClient($request->user(), CatalogueOAuthClient::query()->findOrFail($client));

        return redirect()->route('system.mcp-clients.index')->with('status', 'MCP client revoked. Its connections can no longer access the catalogue.');
    }

    public function grants(Request $request): Response
    {
        return response()->view('identity.integrations', [
            'grants' => CatalogueOAuthGrant::query()->where('user_id', $request->user()->id)->with('client')->latest()->paginate(20),
            'scopeLabels' => CatalogueApiTokens::SCOPES,
        ]);
    }

    public function revokeGrant(Request $request, string $grant, CatalogueOAuth $oauth): RedirectResponse
    {
        $oauth->revokeGrant($request->user(), CatalogueOAuthGrant::query()->where('user_id', $request->user()->id)->findOrFail($grant));

        return redirect()->route('account.integrations.index')->with('status', 'Connection revoked.');
    }

    private function client(Request $request, CatalogueOAuth $oauth): ?CatalogueOAuthClient
    {
        if ($request->query() !== [] || strlen($request->getContent()) > 16384 || ! str_starts_with(strtolower($request->header('Content-Type', '')), 'application/x-www-form-urlencoded')) {
            return null;
        }
        $authorization = $request->header('Authorization');
        if ($authorization !== null) {
            // A request must use exactly one client-authentication method.
            if (! is_string($authorization) || ! str_starts_with($authorization, 'Basic ') || $request->has('client_secret')) {
                return null;
            }
            $decoded = base64_decode(substr($authorization, 6), true);
            if (! is_string($decoded) || ! str_contains($decoded, ':')) {
                return null;
            }
            [$id, $secret] = array_map('urldecode', explode(':', $decoded, 2));
            // A matching body client_id is identification, not a second authentication method.
            if ($request->has('client_id') && $request->input('client_id') !== $id) {
                return null;
            }
        } else {
            $id = $request->input('client_id');
            $secret = $request->input('client_secret');
        }

        return is_string($id) && is_string($secret) ? $oauth->authenticateClient($id, $secret) : null;
    }

    private function validTokenRequest(Request $request): bool
    {
        try {
            validator($request->all(), [
                'grant_type' => ['required', 'string', 'max:40'],
                'resource' => ['required', 'string', 'max:2048'],
                'code' => ['sometimes', 'required', 'string', 'max:200'],
                'redirect_uri' => ['sometimes', 'required', 'string', 'max:2048'],
                'code_verifier' => ['sometimes', 'required', 'string', 'max:128'],
                'refresh_token' => ['sometimes', 'required', 'string', 'max:200'],
                'scope' => ['sometimes', 'required', 'string', 'max:1000'],
            ])->validate();

            return true;
        } catch (ValidationException) {
            return false;
        }
    }
}
