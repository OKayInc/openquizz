<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Identity\CatalogueOAuth;
use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueApiActivity;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueOAuthGrant;
use App\Models\CatalogueVersion;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CatalogueMcpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.url' => 'https://quiz.example.test']);
        Storage::fake(QuestionMedia::DISK);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_mcp_requires_bearer_authentication_and_checks_origins_without_exposing_content(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($user)->rpc('tools/list')->assertUnauthorized()->assertHeader('WWW-Authenticate', CatalogueOAuth::challenge());
        $token = $this->token($user, ['catalogue:read']);
        $this->rpc('tools/list', token: $token, headers: ['Origin' => 'https://untrusted.example.test'])->assertForbidden();
        $this->rpc('tools/list', token: $token, headers: ['Origin' => 'null'])->assertForbidden();
        $this->rpc('tools/list', token: $token, headers: ['Origin' => 'https://chatgpt.com'])->assertOk();
        $this->get('/mcp/catalogue', ['Authorization' => 'Bearer '.$token])->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->delete('/mcp/catalogue', [], ['Authorization' => 'Bearer '.$token])->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->put('/mcp/catalogue', [], ['Authorization' => 'Bearer '.$token])->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->put('/mcp/catalogue', [], ['Authorization' => 'Bearer '.$token, 'Origin' => 'https://untrusted.example.test'])->assertForbidden();
        $this->postJson('/mcp/catalogue?access_token='.$token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_legacy_initialize_notifications_and_protocol_errors_preserve_json_rpc_ids(): void
    {
        $token = $this->token(User::factory()->create(['can_create_events' => true]), ['catalogue:read']);
        $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Test client', 'version' => '1']], $token)
            ->assertOk()->assertJsonPath('id', 'request-1')->assertJsonPath('result.protocolVersion', '2025-11-25')
            ->assertJsonPath('result.serverInfo.name', 'OpenQuizz catalogue');
        $this->postJson('/mcp/catalogue', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->headers($token))->assertStatus(202)->assertContent('');
        $this->rpc('ping', token: $token)->assertOk()->assertJsonPath('id', 'request-1');
        $this->rpc('unknown_method', token: $token)->assertStatus(404)->assertJsonPath('jsonrpc', '2.0')->assertJsonPath('id', 'request-1')->assertJsonPath('error.code', -32601);
        $this->rpc('tools/call', ['name' => 'unregistered_admin_tool', 'arguments' => (object) []], $token)
            ->assertStatus(400)->assertJsonPath('id', 'request-1')->assertJsonPath('error.code', -32602);
        $this->postJson('/mcp/catalogue', [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']], $this->headers($token))
            ->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    public function test_current_protocol_discovery_header_mirroring_and_version_errors(): void
    {
        $token = $this->token(User::factory()->create(['can_create_events' => true]), ['catalogue:read']);
        $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'Modern client', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => (object) []];
        $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'];
        $this->rpc('server/discover', ['_meta' => $meta], $token, $headers)->assertOk()
            ->assertJsonPath('result.resultType', 'complete')->assertJsonPath('result.supportedVersions.0', '2026-07-28');
        $this->rpc('tools/list', ['_meta' => $meta], $token, $headers)->assertStatus(400)->assertJsonPath('error.code', -32020);
        $headers['Mcp-Method'] = 'tools/call';
        $headers['Mcp-Name'] = '=?base64?'.base64_encode('catalogue_capabilities').'?=';
        $this->rpc('tools/call', ['name' => 'catalogue_capabilities', 'arguments' => (object) [], '_meta' => $meta], $token, $headers)
            ->assertOk()->assertJsonPath('result.resultType', 'complete')->assertJsonPath('result.isError', false);
        $headers['Mcp-Name'] = 'different_tool';
        $this->rpc('tools/call', ['name' => 'catalogue_capabilities', 'arguments' => (object) [], '_meta' => $meta], $token, $headers)
            ->assertStatus(400)->assertJsonPath('error.code', -32020);
        $meta['io.modelcontextprotocol/protocolVersion'] = '2099-01-01';
        $headers = ['MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'server/discover'];
        $this->rpc('server/discover', ['_meta' => $meta], $token, $headers)->assertStatus(400)
            ->assertJsonPath('error.code', -32022)->assertJsonPath('error.data.requested', '2099-01-01');
    }

    public function test_tool_discovery_describes_scopes_idempotency_and_write_approvals(): void
    {
        $token = $this->token(User::factory()->create(['can_create_events' => true]), ['catalogue:read']);
        $tools = collect($this->rpc('tools/list', token: $token)->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertFalse($tools['submit_generated_questions']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['submit_generated_questions']['annotations']['idempotentHint']);
        $this->assertSame(['imports:write'], $tools['submit_generated_questions']['securitySchemes'][0]['scopes']);
        $this->assertTrue($tools['catalogue_questions']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['generate_questions']['annotations']['openWorldHint']);
        $this->assertSame(['generation:write'], $tools['generate_questions']['securitySchemes'][0]['scopes']);
        $this->assertContains('submission_key', $tools['submit_generated_questions']['inputSchema']['required']);
        foreach ($tools as $name => $tool) {
            $this->assertFalse($tool['inputSchema']['additionalProperties']);
            $this->assertStringNotContainsString('publish', $name);
        }
        $this->assertFalse($tools->has('create_question'));
        $this->assertFalse($tools->has('revise_question'));
    }

    public function test_adapter_uses_bearer_account_and_preserves_question_ownership_and_paid_answer_privacy(): void
    {
        $author = User::factory()->create(['can_create_events' => true]);
        $other = User::factory()->create(['can_create_events' => true]);
        $mine = $this->version($author, 'My confidential answer');
        $theirs = $this->version($other, 'Other confidential answer');
        $token = $this->token($author, ['catalogue:read']);
        $this->actingAs($other)->callTool('catalogue_question', ['version' => $mine->id], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.data.exact_answer', 'My confidential answer');
        $this->callTool('catalogue_question', ['version' => $theirs->id], $token)->assertOk()
            ->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.status', 404)->assertDontSee('Other confidential answer');
        $this->callTool('catalogue_questions', ['user_id' => $other->id], $token)->assertOk()->assertJsonPath('result.isError', true);
        $theirs->access = 'paid';
        $theirs->save();
        app(QuestionCatalogue::class)->moderate($other, $theirs, 'submit');
        app(QuestionCatalogue::class)->moderate(User::factory()->owner()->create(), $theirs, 'approve');
        $this->callTool('catalogue_question', ['version' => $theirs->id], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.data.locked', true)->assertDontSee('Other confidential answer');
        $this->callTool('catalogue_question_statistics', ['version' => $mine->id], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.status', 403);
        Http::assertNothingSent();
    }

    public function test_tool_pagination_uses_arguments_without_rebinding_the_global_request(): void
    {
        $author = User::factory()->create(['can_create_events' => true]);
        foreach (['First answer', 'Second answer', 'Third answer'] as $answer) {
            $this->version($author, $answer);
        }
        $token = $this->token($author, ['catalogue:read']);
        $first = $this->callTool('catalogue_questions', ['per_page' => 1], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.meta.current_page', 1)
            ->assertJsonPath('result.structuredContent.meta.next_page', 2)
            ->assertJsonPath('result.structuredContent.meta.previous_page', null)
            ->assertJsonMissingPath('result.structuredContent.links')->json('result.structuredContent.data.0.id');
        $second = $this->callTool('catalogue_questions', ['page' => 2, 'per_page' => 1], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.meta.current_page', 2)
            ->assertJsonPath('result.structuredContent.meta.next_page', 3)
            ->assertJsonPath('result.structuredContent.meta.previous_page', 1)->json('result.structuredContent.data.0.id');
        $third = $this->callTool('catalogue_questions', ['page' => 3, 'per_page' => 1], $token)->assertOk()
            ->assertJsonPath('result.structuredContent.meta.current_page', 3)
            ->assertJsonPath('result.structuredContent.meta.next_page', null)->json('result.structuredContent.data.0.id');
        $this->assertCount(3, array_unique([$first, $second, $third]));
        $this->getJson('/api/v1/catalogue/questions?page=2&per_page=1', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('data.0.id', $second)->assertJsonPath('meta.current_page', 2)->assertJsonStructure(['links' => ['next', 'prev']]);
    }

    public function test_external_ai_push_is_idempotent_private_scoped_and_cannot_bypass_required_review(): void
    {
        $author = User::factory()->create(['can_create_events' => true]);
        $token = $this->token($author, ['imports:write']);
        $key = (string) Str::uuid7();
        $payload = ['submission_key' => $key, 'questions' => [[
            'prompt' => 'Which fictional object is the first fixture?', 'answer_type' => 'text', 'exact_answer' => 'Private generated answer',
            'category' => 'Fiction', 'source' => 'AI-generated test content', 'licence' => 'CC0 1.0',
        ]]];
        $response = $this->callTool('submit_generated_questions', $payload, $token)->assertOk()
            ->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.data.provider_id', 'external_ai')
            ->assertJsonPath('result.structuredContent.data.requires_enrichment', true)->assertDontSee('Private generated answer');
        $batchId = $response->json('result.structuredContent.data.id');
        $this->callTool('submit_generated_questions', $payload, $token)->assertOk()->assertJsonPath('result.structuredContent.data.id', $batchId);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $item = CatalogueImportItem::query()->sole();
        $this->assertSame('pending_ai', $item->status);
        $this->assertSame($author->id, $item->user_id);
        $this->callTool('catalogue_import_item', ['batch' => $batchId, 'item' => $item->id], $token)->assertOk()->assertJsonPath('result.structuredContent.status', 403)->assertDontSee('Private generated answer');
        $payload['questions'][0]['prompt'] = 'Changed question with the same submission key';
        $this->callTool('submit_generated_questions', $payload, $token)->assertOk()->assertJsonPath('result.structuredContent.status', 409);
        $reader = $this->token($author, ['catalogue:read']);
        $payload['submission_key'] = (string) Str::uuid7();
        $this->callTool('submit_generated_questions', $payload, $reader)->assertOk()->assertJsonPath('result.structuredContent.status', 403);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        try {
            app(CatalogueImports::class)->promote($author, $item);
            $this->fail('External AI staging bypassed mandatory review.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('catalogue_versions', 0);
        }
        Http::assertNothingSent();
    }

    public function test_mcp_blocks_revoked_tokens_lost_authority_and_live_competitors_and_saves_no_tool_payload(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, ['name' => 'MCP fixture', 'scopes' => ['catalogue:read']]);
        $this->callTool('catalogue_questions', ['q' => 'private search terms'], $issued->plainTextToken)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $activity = CatalogueApiActivity::query()->sole();
        $this->assertSame('mcp/catalogue', $activity->route_pattern);
        foreach (['private search terms', $issued->plainTextToken, '127.0.0.1'] as $secret) {
            $this->assertStringNotContainsString($secret, $activity->toJson());
        }
        $registration = new EventRegistration;
        $registration->event()->associate(TriviaEvent::factory()->create(['state' => 'paused']));
        $registration->user()->associate($user);
        $registration->save();
        $this->rpc('tools/list', token: $issued->plainTextToken)->assertForbidden();
        $registration->delete();
        $user->can_create_events = false;
        $user->save();
        $this->rpc('tools/list', token: $issued->plainTextToken)->assertForbidden();
        app(CatalogueApiTokens::class)->revoke($user, $issued->token);
        $this->rpc('tools/list', token: $issued->plainTextToken)->assertUnauthorized()->assertHeader('WWW-Authenticate', CatalogueOAuth::challenge());
    }

    public function test_resource_bound_oauth_access_works_on_mcp_and_stops_after_grant_revocation(): void
    {
        $owner = User::factory()->owner()->create();
        $author = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueOAuth::class);
        $registered = $service->createClient($owner, ['name' => 'Native ChatGPT', 'redirect_uris' => ['https://chat.example.test/callback'],
            'scopes' => ['catalogue:read', 'imports:write'], 'submission_id' => (string) Str::uuid7()], 'password');
        $verifier = Str::random(64);
        $authorization = ['response_type' => 'code', 'client_id' => $registered['client']->id, 'redirect_uri' => 'https://chat.example.test/callback',
            'resource' => CatalogueOAuth::resource(), 'scope' => 'catalogue:read', 'state' => Str::random(40), 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
        $code = $service->approve($author, $authorization);
        $tokens = $service->exchange($registered['client'], ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => $authorization['redirect_uri'], 'resource' => CatalogueOAuth::resource()]);
        $this->rpc('tools/list', token: $tokens['access_token'])->assertOk();
        $this->callTool('catalogue_capabilities', [], $tokens['access_token'])->assertOk()->assertJsonPath('result.structuredContent.data.scopes', ['catalogue:read']);
        $denied = $this->callTool('submit_generated_questions', ['submission_key' => (string) Str::uuid7(), 'questions' => [[
            'prompt' => 'Which question requires extra permission?', 'answer_type' => 'text', 'exact_answer' => 'This one',
        ]]], $tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.status', 403);
        $this->assertSame([CatalogueOAuth::challenge('imports:write', 'insufficient_scope')], $denied->json('result._meta')['mcp/www_authenticate']);
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $unauthorizedPaid = $this->callTool('generate_questions', ['provider_id' => 'openai', 'topic' => 'Shapes', 'amount' => 1,
            'submission_key' => (string) Str::uuid7()], $tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);
        $this->assertArrayNotHasKey('_meta', $unauthorizedPaid->json('result'), 'Client maximum scope must never be silently expanded.');
        $authorization['scope'] = 'catalogue:read imports:write';
        $code = $service->approve($author, $authorization);
        $tokens = $service->exchange($registered['client'], ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => $authorization['redirect_uri'], 'resource' => CatalogueOAuth::resource()]);
        $this->callTool('submit_generated_questions', ['submission_key' => (string) Str::uuid7(), 'questions' => [[
            'prompt' => 'Which object is an OAuth fixture?', 'answer_type' => 'text', 'exact_answer' => 'A private object',
        ]]], $tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.data.provider_id', 'external_ai');
        $this->assertSame('pending_ai', CatalogueImportItem::query()->sole()->status);
        $active = app(CatalogueApiTokens::class)->authenticate($tokens['access_token'], CatalogueOAuth::resource());
        $service->revokeGrant($author, CatalogueOAuthGrant::query()->findOrFail($active->oauth_grant_id));
        $this->rpc('tools/list', token: $tokens['access_token'])->assertUnauthorized();
    }

    public function test_review_results_request_source_read_consent_and_paid_review_requires_its_own_scope(): void
    {
        $owner = User::factory()->owner()->create();
        $author = User::factory()->create(['can_create_events' => true]);
        $version = app(ManageCatalogue::class)->save($author, null, [
            'prompt' => 'Which answer is private?', 'answer_type' => 'text', 'exact_answer' => 'Private review answer',
            'submission_key' => (string) Str::uuid7(),
        ]);
        $credential = app(CatalogueApiTokens::class)->issue($author, ['name' => 'Review fixture', 'scopes' => ['reviews:request']]);
        $review = app(CatalogueReviews::class)->request($author, $credential->token, [
            'target_type' => 'catalogue_version', 'target_id' => $version->id, 'submission_key' => (string) Str::uuid7(),
        ]);
        $oauth = app(CatalogueOAuth::class);
        $registered = $oauth->createClient($owner, [
            'name' => 'Review consent fixture', 'redirect_uris' => ['https://chat.example.test/callback'],
            'scopes' => ['reviews:request', 'catalogue:read', 'reviews:write'], 'submission_id' => (string) Str::uuid7(),
        ], 'password');
        $verifier = Str::random(64);
        $code = $oauth->approve($author, [
            'response_type' => 'code', 'client_id' => $registered['client']->id, 'redirect_uri' => 'https://chat.example.test/callback',
            'resource' => CatalogueOAuth::resource(), 'scope' => 'reviews:request', 'state' => Str::random(40),
            'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
        $tokens = $oauth->exchange($registered['client'], ['grant_type' => 'authorization_code', 'code' => $code,
            'code_verifier' => $verifier, 'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource()]);
        $this->callTool('question_review', ['review' => $review->id], $tokens['access_token'])->assertOk()
            ->assertJsonPath('result.isError', false)->assertDontSee('Private review answer');
        foreach (['question_review_result' => 'catalogue:read', 'start_question_review' => 'reviews:write'] as $tool => $scope) {
            $response = $this->callTool($tool, ['review' => $review->id], $tokens['access_token'])->assertOk()
                ->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.status', 403)
                ->assertDontSee('Private review answer');
            $this->assertSame([CatalogueOAuth::challenge($scope, 'insufficient_scope')], $response->json('result._meta')['mcp/www_authenticate']);
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('catalogue_review_calls', 0);
    }

    public function test_oauth_native_generation_calls_the_provider_once_and_expired_access_pauses_new_work(): void
    {
        $owner = User::factory()->owner()->create();
        $author = User::factory()->create(['can_create_events' => true]);
        app(CatalogueAiSettings::class)->update($owner, 'openai', [
            'enabled' => true, 'model' => 'fixture-model', 'api_key' => 'sk-test-oauth-provider-not-real',
            'max_batch_size' => 1, 'max_output_tokens' => 1024,
            'daily_request_limit' => 5, 'author_daily_request_limit' => 5, 'max_active_requests' => 2,
        ]);
        $oauth = app(CatalogueOAuth::class);
        $registered = $oauth->createClient($owner, ['name' => 'Paid generation client',
            'redirect_uris' => ['https://chat.example.test/callback'], 'scopes' => ['generation:write', 'generation:read'],
            'submission_id' => (string) Str::uuid7()], 'password');
        $verifier = Str::random(64);
        $code = $oauth->approve($author, [
            'response_type' => 'code', 'client_id' => $registered['client']->id, 'redirect_uri' => 'https://chat.example.test/callback',
            'resource' => CatalogueOAuth::resource(), 'scope' => 'generation:write generation:read', 'state' => Str::random(40),
            'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
        $tokens = $oauth->exchange($registered['client'], ['grant_type' => 'authorization_code', 'code' => $code,
            'code_verifier' => $verifier, 'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource()]);
        $brief = ['provider_id' => 'openai', 'topic' => 'Simple geometric shapes', 'amount' => 1,
            'answer_types' => ['multiple_choice'], 'max_output_tokens' => 1024, 'graphics' => 'none', 'submission_key' => (string) Str::uuid7()];
        $first = $this->callTool('generate_questions', $brief, $tokens['access_token'])->assertOk()
            ->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.data.status', 'queued')
            ->assertDontSee('sk-test-oauth-provider-not-real')->json('result.structuredContent.data.id');
        $this->callTool('generate_questions', $brief, $tokens['access_token'])->assertOk()->assertJsonPath('result.structuredContent.data.id', $first);
        $row = [
            'question' => [
                'prompt' => 'Which shape has three sides?', 'answer_type' => 'multiple_choice',
                'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1, 'exact_answer' => null,
                'alternative_answers' => [], 'category' => 'Geometry', 'subcategory' => null, 'tags' => null,
                'difficulty' => 'easy', 'language' => 'en', 'audience_tags' => ['Families'], 'education_level' => 'Grade 1',
                'country' => null, 'geographic_relevance' => null, 'time_limit_seconds' => 20,
                'recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 200,
            ],
            'explanation' => 'A triangle has three sides.', 'graphic_brief' => null, 'uncertainties' => [], 'unverified_references' => [],
        ];
        Http::fake([OpenAiProvider::ENDPOINT => Http::response([
            'id' => 'resp_oauth_fixture', 'model' => 'fixture-model', 'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [[
                'type' => 'output_text', 'text' => json_encode(['questions' => [$row]]),
            ]]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 200, 'total_tokens' => 300],
        ])]);
        app(CatalogueGenerations::class)->process($first);
        $this->assertSame('complete', CatalogueGeneration::query()->findOrFail($first)->status);
        $this->assertSame('pending_ai', CatalogueImportItem::query()->sole()->status);
        $this->assertDatabaseCount('catalogue_versions', 0);
        Http::assertSentCount(1);
        $brief['submission_key'] = (string) Str::uuid7();
        $second = $this->callTool('generate_questions', $brief, $tokens['access_token'])->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.data.id');
        CatalogueApiToken::query()->where('user_id', $author->id)->update(['expires_at' => now()->subSecond()]);
        app(CatalogueGenerations::class)->process($second);
        $paused = CatalogueGeneration::query()->findOrFail($second);
        $this->assertSame('paused', $paused->status);
        $this->assertSame(0, $paused->attempts);
        Http::assertSentCount(1);
    }

    private function token(User $user, array $scopes): string
    {
        return app(CatalogueApiTokens::class)->issue($user, ['name' => 'MCP test', 'scopes' => $scopes])->plainTextToken;
    }

    private function version(User $user, string $answer): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($user, null, ['prompt' => 'Which answer belongs to this fixture?', 'answer_type' => 'text',
            'exact_answer' => $answer, 'source' => 'Original fixture', 'licence' => 'CC0 1.0', 'submission_key' => (string) Str::uuid7()]);
    }

    private function headers(?string $token): array
    {
        return ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-11-25', ...($token === null ? [] : ['Authorization' => 'Bearer '.$token])];
    }

    private function rpc(string $method, array $params = [], ?string $token = null, array $headers = []): TestResponse
    {
        return $this->postJson('/mcp/catalogue', ['jsonrpc' => '2.0', 'id' => 'request-1', 'method' => $method, 'params' => $params ?: (object) []], [...$this->headers($token), ...$headers]);
    }

    private function callTool(string $name, array $arguments, string $token): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments ?: (object) []], $token);
    }
}
