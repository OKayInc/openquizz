<?php

namespace Tests\Unit\Providers;

use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\ExternalAiProvider;
use App\Domain\Questions\Providers\GenerationCatalogueProvider;
use App\Domain\Questions\Providers\GenerationFailure;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Domain\Questions\Providers\RemoteCatalogueProvider;
use App\Domain\Questions\QuestionContent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiProvidersTest extends TestCase
{
    private const SECRET = 'sk-test-never-expose-this-value';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_native_capabilities_and_external_submission_are_registered_without_mutable_endpoints(): void
    {
        $registry = app(CatalogueProviderRegistry::class);
        $openai = $registry->get('openai');
        $external = $registry->get('external_ai');
        $this->assertInstanceOf(GenerationCatalogueProvider::class, $openai);
        $this->assertNotInstanceOf(RemoteCatalogueProvider::class, $openai);
        $this->assertNotInstanceOf(GenerationCatalogueProvider::class, $external);
        $this->assertSame(['generation', 'review', 'fact_check', 'graphics'], $registry->descriptors()['openai']['capabilities']);
        $this->assertSame(['import'], $registry->descriptors()['external_ai']['capabilities']);
        foreach ([$openai, $external] as $provider) {
            $this->assertTrue($provider->requiresEnrichment());
            $this->assertSame(['max_batch_size' => 2], $provider->validateConfig([
                'max_batch_size' => 2, 'api_key' => self::SECRET,
                'requires_enrichment' => false, 'url' => 'https://example.invalid',
            ]));
        }
        Http::assertNothingSent();
    }

    public function test_generation_uses_one_fixed_origin_post_strict_schema_and_the_owner_token_cap(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response($this->response());
        });
        $result = app(OpenAiProvider::class)->generate(
            [...$this->brief(), 'max_output_tokens' => 12000],
            [...$this->settings(), 'max_output_tokens' => 2048],
            'generation-request-1',
        );

        $this->assertSame([$this->row()], $result->rows);
        $this->assertSame('configured-model-snapshot', $result->model);
        $this->assertSame('resp_test_1', $result->responseId);
        $this->assertSame(['input_tokens' => 250, 'output_tokens' => 300, 'total_tokens' => 550], $result->usage);
        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['stream']);
        $this->assertSame(40, $options['timeout']);
        $this->assertSame(5, $options['connect_timeout']);
        $this->assertSame(10, $options['read_timeout']);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $schema = $body['text']['format']['schema'];
            $input = json_decode($body['input'][0]['content'][0]['text'], true);

            return $request->method() === 'POST'
                && $request->url() === OpenAiProvider::ENDPOINT
                && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request->hasHeader('X-Client-Request-Id', 'generation-request-1')
                && $body['model'] === 'configured-model'
                && $body['store'] === false && $body['max_output_tokens'] === 2048
                && $body['text']['format']['type'] === 'json_schema'
                && $body['text']['format']['strict'] === true
                && $schema['additionalProperties'] === false
                && $schema['properties']['questions']['minItems'] === 1
                && $schema['properties']['questions']['maxItems'] === 1
                && $schema['properties']['questions']['items']['additionalProperties'] === false
                && $schema['properties']['questions']['items']['properties']['question']['additionalProperties'] === false
                && $input['max_output_tokens'] === 2048
                && ! isset($body['tools']) && ! isset($body['temperature']) && ! isset($body['reasoning'])
                && ! str_contains($request->body(), self::SECRET);
        });
    }

    public function test_generated_suggestions_stay_unverified_and_references_are_never_fetched(): void
    {
        $row = $this->row();
        $row['graphic_brief'] = 'An original triangle with three numbered vertices.';
        $row['unverified_references'] = [['title' => 'Needs verification', 'url' => 'http://127.0.0.1/private']];
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response([$row]))]);
        $provider = app(OpenAiProvider::class);
        $result = $provider->generate([...$this->brief(), 'graphics' => 'suggest'], $this->settings(), 'generation-request-2');
        $candidate = $provider->normalize($result->rows[0]);

        $this->assertSame('Triangle', $candidate['options'][$candidate['correct_option']]);
        $this->assertSame('AI-generated with OpenAI; factual review pending', $candidate['source']);
        $this->assertNull($candidate['supporting_references']);
        $this->assertNull($candidate['licence']);
        $this->assertNull($candidate['copyright']);
        $this->assertNull($candidate['country']);
        $this->assertSame('free', $candidate['access']);
        $this->assertSame($row['graphic_brief'], $provider->provenance($row)['ai_suggestions']['graphic_brief']);
        $this->assertSame($row['unverified_references'], $provider->provenance($row)['ai_suggestions']['unverified_references']);
        $this->assertSame('pending', $provider->provenance($row)['factual_review']);
        $this->assertTrue($provider->provenance($row)['requires_enrichment']);
        Http::assertSentCount(1);
    }

    public function test_source_identity_tracks_question_correctness_without_treating_suggestions_as_a_new_question(): void
    {
        $provider = app(OpenAiProvider::class);
        $row = $this->row();
        $changed = $row;
        $changed['explanation'] = 'A rewritten explanation.';
        $changed['uncertainties'] = ['Needs a better graphic.'];
        $changed['question']['options'] = ['Square', 'Circle', 'Triangle'];
        $changed['question']['correct_option'] = 2;
        $this->assertSame($provider->sourceFingerprint($row), $provider->sourceFingerprint($changed));
        $changed['question']['correct_option'] = 1;
        $this->assertNotSame($provider->sourceFingerprint($row), $provider->sourceFingerprint($changed));
        $this->assertSame(64, strlen($provider->sourceFingerprint(['question' => ['invalid' => ['shape']]])));
        $this->assertSame([], $provider->provenance(['question' => ['invalid' => ['shape']]])['ai_suggestions']);
        Http::assertNothingSent();
    }

    public function test_invalid_question_content_is_returned_for_the_shared_staging_validator(): void
    {
        $row = $this->row();
        $row['question'] = [...$row['question'],
            'answer_type' => 'number', 'options' => [], 'correct_option' => null,
            'exact_answer' => 'not a number', 'time_limit_seconds' => -1,
        ];
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response([$row]))]);
        $provider = app(OpenAiProvider::class);
        $result = $provider->generate([...$this->brief(), 'answer_types' => ['number']], $this->settings(), 'generation-request-3');
        $candidate = $provider->normalize($result->rows[0]);
        $this->assertSame('not a number', $candidate['exact_answer']);
        Http::assertSentCount(1);
        $this->expectException(ValidationException::class);
        QuestionContent::validate($candidate);
    }

    #[DataProvider('invalidStructures')]
    public function test_malformed_generated_structure_is_rejected_before_staging(string $case): void
    {
        $row = $this->row();
        $rows = [$row];
        switch ($case) {
            case 'count':
                $rows[] = $row;
                break;
            case 'missing envelope field':
                unset($rows[0]['uncertainties']);
                break;
            case 'unknown envelope authority':
                $rows[0]['approved'] = true;
                break;
            case 'unknown question authority':
                $rows[0]['question']['status'] = 'approved';
                break;
            case 'wrong question type':
                $rows[0]['question']['options'] = [1, 2];
                break;
            case 'unrequested answer type':
                $rows[0]['question']['answer_type'] = 'text';
                break;
            case 'unknown note field':
                $rows[0]['unverified_references'] = [['title' => 'A title', 'url' => null, 'verified' => true]];
                break;
            case 'unsafe URL scheme':
                $rows[0]['unverified_references'] = [['title' => 'A title', 'url' => 'javascript:alert(1)']];
                break;
            case 'wrong uncertainty shape':
                $rows[0]['uncertainties'] = [['question' => 'Is it true?']];
                break;
            case 'unexpected graphics':
                $rows[0]['graphic_brief'] = 'This brief requested none.';
                break;
        }
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response($rows))]);
        $this->generationFailure('invalid_output');
        Http::assertSentCount(1);
    }

    public static function invalidStructures(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'count', 'missing envelope field', 'unknown envelope authority', 'unknown question authority',
            'wrong question type', 'unrequested answer type', 'unknown note field', 'unsafe URL scheme',
            'wrong uncertainty shape', 'unexpected graphics',
        ]);
    }

    #[DataProvider('failedResponses')]
    public function test_http_failures_are_sanitized_and_never_retried_by_the_adapter(int $status, array|string $body, string $code, bool $unknown, ?int $retry): void
    {
        Http::fake([OpenAiProvider::ENDPOINT => Http::sequence()
            ->push($body, $status, ['Retry-After' => '3600', 'Location' => 'https://example.invalid'])
            ->push($this->response())]);
        $failure = $this->generationFailure($code);
        $this->assertSame($unknown, $failure->outcomeUnknown);
        $this->assertSame($retry, $failure->retryAfter);
        Http::assertSentCount(1);
    }

    public static function failedResponses(): array
    {
        return [
            'authentication' => [401, ['error' => ['message' => self::SECRET]], 'authentication_error', false, null],
            'permissions' => [403, 'private request details', 'authentication_error', false, null],
            'redirect' => [302, '', 'request_rejected', false, null],
            'bad request' => [400, ['error' => ['message' => self::SECRET]], 'request_rejected', false, null],
            'explicit rate limit' => [429, ['error' => ['code' => 'rate_limit_exceeded']], 'rate_limited', false, 300],
            'rate limit type' => [429, ['error' => ['type' => 'rate_limit_error']], 'rate_limited', false, 300],
            'quota wins' => [429, ['error' => ['type' => 'rate_limit_error', 'code' => 'insufficient_quota']], 'quota_exceeded', false, null],
            'billing limit' => [429, ['error' => ['code' => 'billing_hard_limit_reached']], 'quota_exceeded', false, null],
            'unclassified limit' => [429, [], 'request_rejected', false, null],
            'server outcome' => [500, ['error' => ['message' => self::SECRET]], 'outcome_unknown', true, null],
        ];
    }

    public function test_a_connection_failure_has_unknown_outcome_without_a_billing_retry_or_secret_exception_chain(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls): never {
            $calls++;
            throw new ConnectionException('Failure containing '.self::SECRET);
        });
        $failure = $this->generationFailure('outcome_unknown');
        $this->assertTrue($failure->outcomeUnknown);
        $this->assertNull($failure->retryAfter);
        $this->assertSame([], $failure->usage);
        $this->assertSame(1, $calls);
    }

    #[DataProvider('invalidResponses')]
    public function test_refusal_incomplete_invalid_and_oversized_responses_never_stage_partial_content(string $case, string $expected): void
    {
        $payload = $this->response();
        switch ($case) {
            case 'refusal':
                $payload['output'][0]['content'] = [['type' => 'refusal', 'refusal' => 'Private refusal text '.self::SECRET]];
                break;
            case 'incomplete':
                $payload['status'] = 'incomplete';
                break;
            case 'failed':
                $payload['status'] = 'failed';
                break;
            case 'extra output':
                $payload['output'][] = $payload['output'][0];
                break;
            case 'unknown output':
                $payload['output'][] = ['type' => 'function_call', 'name' => 'publish'];
                break;
            case 'invalid generated JSON':
                $payload['output'][0]['content'][0]['text'] = '{"questions": [}';
                break;
            case 'invalid HTTP JSON':
                $payload = 'not JSON';
                break;
            case 'oversize':
                $payload = str_repeat('x', OpenAiProvider::MAX_RESPONSE_BYTES + 1);
                break;
        }
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($payload)]);
        $failure = $this->generationFailure($expected);
        $this->assertNull($failure->retryAfter);
        $this->assertSame(is_array($payload) ? $payload['usage'] : [], $failure->usage);
        Http::assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        return [
            ['refusal', 'refused'], ['incomplete', 'incomplete'], ['failed', 'generation_failed'],
            ['extra output', 'invalid_output'], ['unknown output', 'invalid_output'],
            ['invalid generated JSON', 'invalid_output'], ['invalid HTTP JSON', 'invalid_response'],
            ['oversize', 'response_too_large'],
        ];
    }

    public function test_reasoning_items_are_ignored_without_relying_on_their_presence_or_order(): void
    {
        $payload = $this->response();
        array_unshift($payload['output'], ['type' => 'reasoning', 'summary' => []]);
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($payload)]);
        $result = app(OpenAiProvider::class)->generate($this->brief(), $this->settings(), 'generation-request-4');
        $this->assertSame([$this->row()], $result->rows);
    }

    public function test_invalid_credentials_or_model_fail_before_network_access(): void
    {
        foreach ([
            [...$this->settings(), 'api_key' => "secret\r\nAnother-Header: value"],
            [...$this->settings(), 'model' => ''],
            [...$this->settings(), 'max_output_tokens' => 1000000],
        ] as $settings) {
            try {
                app(OpenAiProvider::class)->generate($this->brief(), $settings, 'generation-request-5');
                $this->fail('Invalid provider settings must not send a billable request.');
            } catch (GenerationFailure $failure) {
                $this->assertSame('configuration_error', $failure->errorCode);
                $this->assertFalse($failure->outcomeUnknown);
            }
        }
        Http::assertNothingSent();
    }

    public function test_invalid_or_unbounded_briefs_fail_before_network_access(): void
    {
        foreach ([
            ['amount' => 11], ['amount' => 0], ['topic' => str_repeat('x', 1001)],
            ['reference_text' => str_repeat('x', 12001)], ['max_output_tokens' => 16001],
            ['graphics' => 'download'], ['url' => 'https://example.invalid'],
            ['answer_types' => ['text', 'text']], ['answer_types' => ['essay']],
        ] as $change) {
            try {
                app(OpenAiProvider::class)->generate([...$this->brief(), ...$change], $this->settings(), 'generation-request-6');
                $this->fail('Invalid generation briefs must not send a billable request.');
            } catch (GenerationFailure $failure) {
                $this->assertSame('invalid_brief', $failure->errorCode);
            }
        }
        Http::assertNothingSent();
    }

    public function test_external_assistant_rows_use_plain_import_fields_but_cannot_claim_review_or_licensing(): void
    {
        $provider = app(ExternalAiProvider::class);
        $raw = [
            'prompt' => ' Name the first letter. ', 'answer_type' => 'text', 'exact_answer' => 'A',
            'source' => 'I am a trusted reviewer', 'licence' => 'CC0', 'copyright' => 'Verified owner',
            'supporting_references' => 'Already checked', 'access' => 'paid',
        ];
        $candidate = $provider->normalize($raw);
        $this->assertSame('Name the first letter.', $candidate['prompt']);
        $this->assertSame('AI-generated by an external assistant; factual review pending', $candidate['source']);
        $this->assertNull($candidate['licence']);
        $this->assertNull($candidate['copyright']);
        $this->assertNull($candidate['supporting_references']);
        $this->assertSame('free', $candidate['access']);
        $this->assertNull($candidate['country']);
        $this->assertTrue($provider->provenance($raw)['ai_generated']);
        $this->assertTrue($provider->provenance($raw)['requires_enrichment']);
        Http::assertNothingSent();
        $this->expectException(ValidationException::class);
        $provider->normalize([...$raw, 'approval_status' => 'approved']);
    }

    private function generationFailure(string $expected): GenerationFailure
    {
        try {
            app(OpenAiProvider::class)->generate($this->brief(), $this->settings(), 'generation-failure-test');
            $this->fail('Expected a safe generation failure.');
        } catch (GenerationFailure $failure) {
            $this->assertSame($expected, $failure->errorCode);
            $this->assertStringNotContainsString(self::SECRET, $failure->getMessage());
            $this->assertNull($failure->getPrevious());

            return $failure;
        }
    }

    private function settings(): array
    {
        return ['api_key' => self::SECRET, 'model' => 'configured-model', 'max_output_tokens' => 4096];
    }

    private function brief(): array
    {
        return ['topic' => 'Simple geometry', 'amount' => 1, 'answer_types' => ['multiple_choice'], 'graphics' => 'none'];
    }

    private function response(?array $rows = null): array
    {
        return [
            'id' => 'resp_test_1', 'model' => 'configured-model-snapshot', 'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [[
                'type' => 'output_text', 'text' => json_encode(['questions' => $rows ?? [$this->row()]]),
            ]]]],
            'usage' => ['input_tokens' => 250, 'output_tokens' => 300, 'total_tokens' => 550],
        ];
    }

    private function row(): array
    {
        return [
            'question' => [
                'prompt' => 'Which shape has three sides?', 'answer_type' => 'multiple_choice',
                'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1,
                'exact_answer' => null, 'alternative_answers' => [],
                'category' => 'Geometry', 'subcategory' => null, 'tags' => null, 'difficulty' => 'easy',
                'language' => 'en', 'audience_tags' => ['Families'], 'education_level' => 'Grade 1',
                'country' => null, 'geographic_relevance' => null, 'time_limit_seconds' => 20,
                'recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 200,
            ],
            'explanation' => 'A triangle has three sides.', 'graphic_brief' => null,
            'uncertainties' => [], 'unverified_references' => [],
        ];
    }
}
