<?php

namespace Tests\Unit\Providers;

use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\GenerationFailure;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Domain\Questions\Providers\OpenAiReviewProvider;
use App\Domain\Questions\Providers\ReviewCatalogueProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiReviewProvidersTest extends TestCase
{
    private const SECRET = 'sk-test-never-expose-review-credential';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/jv8AAAAASUVORK5CYII=';

    private const CHECKS = ['accuracy', 'question_type', 'category', 'wording', 'graphics', 'scoring', 'answering_time'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_review_uses_explicit_models_strict_schema_bounded_search_and_one_fixed_origin_call(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response($this->response());
        });
        $provider = app(CatalogueProviderRegistry::class)->get('openai');
        $this->assertInstanceOf(ReviewCatalogueProvider::class, $provider);
        $result = $provider->review($this->context(), $this->settings(), 'review-request-1');

        $this->assertSame('Which shape has exactly three sides?', $result->question['prompt']);
        $this->assertSame('review-model-snapshot', $result->model);
        $this->assertSame('resp_review_fixture', $result->responseId);
        $this->assertSame(['input_tokens' => 140, 'output_tokens' => 240, 'total_tokens' => 380], $result->usage);
        $this->assertSame('supported', $result->findings['accuracy']['status']);
        $this->assertSame('An original triangle without an answer label.', $result->graphicBrief);
        $this->assertSame($result->question, $result->toArray()['question']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['stream']);
        $this->assertSame(35, $options['timeout']);
        $this->assertSame(5, $options['connect_timeout']);
        $this->assertSame(5, $options['read_timeout']);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === OpenAiReviewProvider::ENDPOINT && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request->hasHeader('X-Client-Request-Id', 'review-request-1')
                && $body['model'] === 'review-model' && $body['store'] === false && $body['max_output_tokens'] === 4096
                && $body['text']['format']['type'] === 'json_schema' && $body['text']['format']['strict'] === true
                && $body['text']['format']['schema']['additionalProperties'] === false
                && $body['text']['format']['schema']['properties']['question']['additionalProperties'] === false
                && array_keys($body['text']['format']['schema']['properties']['findings']['properties']) === self::CHECKS
                && $body['tools'] === [['type' => 'web_search', 'search_context_size' => 'low']]
                && $body['tool_choice'] === 'required'
                && $body['include'] === ['web_search_call.action.sources'] && $body['max_tool_calls'] === 2
                && ! str_contains($request->body(), self::SECRET);
        });
    }

    public function test_only_actual_tool_sources_are_retrieved_and_source_provenance_cannot_be_rewritten(): void
    {
        $context = $this->context();
        $context['reference_text'] = 'A supplied geometry lesson, not independently verified.';
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $result = app(OpenAiProvider::class)->review($context, $this->settings(), 'review-request-2');
        $evidence = collect($result->evidence)->keyBy('url');

        $this->assertTrue($evidence['https://example.test/geometry']['retrieved']);
        $this->assertSame('web_search', $evidence['https://example.test/geometry']['kind']);
        $this->assertSame('A triangle has three sides.', $evidence['https://example.test/geometry']['claim']);
        $this->assertFalse($evidence['https://example.test/model-suggestion']['retrieved']);
        $this->assertSame('unverified_suggestion', $evidence['https://example.test/model-suggestion']['kind']);
        $this->assertFalse(collect($result->evidence)->firstWhere('kind', 'supplied_reference')['retrieved']);
        foreach (['source', 'supporting_references', 'licence', 'copyright', 'access', 'answer_mode', 'buzzer_delivery', 'prompt_image_ids'] as $field) {
            $this->assertSame($context['question'][$field], $result->question[$field]);
        }
        $this->assertArrayNotHasKey('approved', $result->toArray());
        Http::assertSentCount(1);
    }

    public function test_invented_references_and_annotations_without_a_search_do_not_support_accuracy(): void
    {
        $payload = $this->response(search: false);
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($payload)]);
        $result = app(OpenAiProvider::class)->review($this->context(), $this->settings(), 'review-request-3');

        $this->assertSame('uncertain', $result->findings['accuracy']['status']);
        $this->assertStringContainsString('No independently retrieved', implode(' ', $result->uncertainties));
        $this->assertSame([], array_values(array_filter($result->evidence, fn (array $entry): bool => $entry['retrieved'])));
        Http::assertSentCount(1);
    }

    public function test_disabling_search_preserves_reference_uncertainty_and_does_not_enable_another_tool(): void
    {
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response(search: false))]);
        $result = app(OpenAiProvider::class)->review($this->context(), [...$this->settings(), 'web_search_enabled' => false], 'review-request-4');

        $this->assertSame('uncertain', $result->findings['accuracy']['status']);
        Http::assertSent(fn (Request $request): bool => ! isset($request->data()['tools']) && ! isset($request->data()['include']));
    }

    public function test_a_selected_editorial_check_does_not_change_unrequested_classification_scoring_or_type(): void
    {
        $context = [...$this->context(), 'checks' => ['wording']];
        $document = $this->document(['wording']);
        $document['question']['category'] = 'Unrequested category';
        $document['question']['recommended_correct_points'] = 999;
        $document['question']['answer_type'] = 'text';
        $document['graphic_brief'] = 'An unrequested illustration.';
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response($document, false))]);
        $result = app(OpenAiProvider::class)->review($context, $this->settings(), 'review-request-5');

        $this->assertSame($document['question']['prompt'], $result->question['prompt']);
        $this->assertSame($context['question']['category'], $result->question['category']);
        $this->assertSame($context['question']['answer_type'], $result->question['answer_type']);
        $this->assertSame($context['question']['recommended_correct_points'], $result->question['recommended_correct_points']);
        $this->assertNull($result->graphicBrief);
        Http::assertSent(fn (Request $request): bool => ! isset($request->data()['tools']));
    }

    public function test_source_media_is_sent_as_bounded_vision_input_without_exposing_storage_paths(): void
    {
        $context = $this->context();
        $context['question']['prompt_image_ids'] = ['private-media-identity'];
        $context['images'] = [['data_url' => 'data:image/png;base64,'.self::PNG, 'label' => 'Prompt image 1']];
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $result = app(OpenAiProvider::class)->review($context, $this->settings(), 'review-request-6');

        $this->assertSame('supported', $result->findings['accuracy']['status']);
        $this->assertSame(['private-media-identity'], $result->question['prompt_image_ids']);
        Http::assertSent(function (Request $request): bool {
            $content = $request->data()['input'][0]['content'];

            return $content[2] === ['type' => 'input_image', 'image_url' => 'data:image/png;base64,'.self::PNG, 'detail' => 'auto']
                && ! str_contains($content[0]['text'], 'private-media-identity');
        });
    }

    public function test_missing_source_images_and_changed_answer_images_cannot_claim_resolved_visual_accuracy(): void
    {
        $context = $this->context();
        $context['question']['prompt_image_ids'] = ['unseen-prompt-image'];
        $context['question']['option_media_ids'] = ['0' => 'unseen-option-image'];
        $document = $this->document();
        $document['question']['options'] = ['Circle', 'Triangle', 'Rectangle'];
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response($document))]);
        $result = app(OpenAiProvider::class)->review($context, $this->settings(), 'review-request-7');

        $this->assertSame('uncertain', $result->findings['accuracy']['status']);
        $this->assertStringContainsString('were not supplied', implode(' ', $result->uncertainties));
        $this->assertStringContainsString('Answer choices changed', implode(' ', $result->uncertainties));
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_review_structure_never_grants_model_authority(string $case): void
    {
        $document = $this->document();
        switch ($case) {
            case 'approval':
                $document['approved'] = true;
                break;
            case 'source overwrite':
                $document['question']['source'] = 'Verified by AI';
                break;
            case 'licence overwrite':
                $document['question']['licence'] = 'CC0';
                break;
            case 'publication':
                $document['question']['status'] = 'published';
                break;
            case 'missing check':
                unset($document['findings']['accuracy']);
                break;
            case 'unsupported status':
                $document['findings']['accuracy']['status'] = 'human_approved';
                break;
            case 'wrong answer type':
                $document['question']['answer_type'] = 'essay';
                break;
            case 'wrong option shape':
                $document['question']['options'] = [['download' => 'https://example.test/image']];
                break;
            case 'unsafe URL':
                $document['references'][0]['url'] = 'javascript:alert(1)';
                break;
            case 'reference authority':
                $document['references'][0]['verified'] = true;
                break;
            case 'unbounded findings':
                $document['findings']['accuracy']['summary'] = str_repeat('x', 4001);
                break;
        }
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response($document))]);
        $failure = $this->failure(fn () => app(OpenAiProvider::class)->review($this->context(), $this->settings(), 'invalid-review'), 'invalid_output');
        $this->assertSame($this->response()['usage'], $failure->usage);
        Http::assertSentCount(1);
    }

    public static function invalidDocuments(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'approval', 'source overwrite', 'licence overwrite', 'publication', 'missing check', 'unsupported status',
            'wrong answer type', 'wrong option shape', 'unsafe URL', 'reference authority', 'unbounded findings',
        ]);
    }

    #[DataProvider('failedResponses')]
    public function test_http_failures_are_sanitized_and_billable_requests_are_not_retried(int $status, array|string $body, string $code, bool $unknown, ?int $retry): void
    {
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::sequence()
            ->push($body, $status, ['Retry-After' => '900', 'Location' => 'https://example.test/untrusted'])
            ->push($this->response())]);
        $failure = $this->failure(fn () => app(OpenAiProvider::class)->review($this->context(), $this->settings(), 'failed-review'), $code);
        $this->assertSame($unknown, $failure->outcomeUnknown);
        $this->assertSame($retry, $failure->retryAfter);
        Http::assertSentCount(1);
    }

    public static function failedResponses(): array
    {
        return [
            'auth' => [401, ['error' => ['message' => self::SECRET]], 'authentication_error', false, null],
            'forbidden' => [403, self::SECRET, 'authentication_error', false, null],
            'redirect' => [302, '', 'request_rejected', false, null],
            'bad request' => [400, self::SECRET, 'request_rejected', false, null],
            'rate limit' => [429, ['error' => ['code' => 'rate_limit_exceeded']], 'rate_limited', false, 300],
            'quota' => [429, ['error' => ['type' => 'rate_limit_error', 'code' => 'insufficient_quota']], 'quota_exceeded', false, null],
            'unknown limit' => [429, ['error' => ['message' => self::SECRET]], 'request_rejected', false, null],
            'server' => [503, self::SECRET, 'outcome_unknown', true, null],
        ];
    }

    public function test_connection_failure_is_unknown_and_never_leaks_the_http_exception(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls): never {
            $calls++;
            throw new ConnectionException('Private provider response with '.self::SECRET);
        });
        $failure = $this->failure(fn () => app(OpenAiProvider::class)->review($this->context(), $this->settings(), 'unknown-review'), 'outcome_unknown');
        $this->assertTrue($failure->outcomeUnknown);
        $this->assertSame([], $failure->usage);
        $this->assertSame(1, $calls);
    }

    #[DataProvider('invalidResponses')]
    public function test_refusal_incomplete_unknown_outputs_and_oversize_responses_are_safe(string $case, string $expected): void
    {
        $payload = $this->response();
        switch ($case) {
            case 'refusal':
                $payload['output'][1]['content'] = [['type' => 'refusal', 'refusal' => self::SECRET]];
                break;
            case 'incomplete':
                $payload['status'] = 'incomplete';
                break;
            case 'failed':
                $payload['status'] = 'failed';
                break;
            case 'unsupported tool':
                $payload['output'][] = ['type' => 'function_call', 'name' => 'approve_question'];
                break;
            case 'invalid JSON document':
                $payload['output'][1]['content'][0]['text'] = '{"question": ]}';
                break;
            case 'invalid HTTP JSON':
                $payload = 'not JSON';
                break;
            case 'oversize':
                $payload = str_repeat('x', OpenAiReviewProvider::MAX_RESPONSE_BYTES + 1);
                break;
        }
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($payload)]);
        $failure = $this->failure(fn () => app(OpenAiProvider::class)->review($this->context(), $this->settings(), 'invalid-response-review'), $expected);
        $this->assertSame(is_array($payload) ? $payload['usage'] : [], $failure->usage);
        Http::assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        return [
            ['refusal', 'refused'], ['incomplete', 'incomplete'], ['failed', 'review_failed'],
            ['unsupported tool', 'invalid_output'], ['invalid JSON document', 'invalid_output'],
            ['invalid HTTP JSON', 'invalid_response'], ['oversize', 'response_too_large'],
        ];
    }

    public function test_invalid_settings_and_unbounded_sources_fail_before_an_external_call(): void
    {
        foreach ([
            [...$this->settings(), 'api_key' => "secret\r\nInjected: value"],
            [...$this->settings(), 'model' => ''],
            [...$this->settings(), 'web_search_enabled' => 'true'],
            [...$this->settings(), 'max_output_tokens' => 16001],
        ] as $settings) {
            $this->failure(fn () => app(OpenAiProvider::class)->review($this->context(), $settings, 'invalid-settings'), 'configuration_error');
        }
        foreach ([
            ['checks' => ['accuracy', 'accuracy']], ['checks' => ['publish']],
            ['reference_text' => str_repeat('x', 12001)], ['endpoint' => 'https://example.test'],
            ['images' => [['data_url' => 'https://example.test/private.png']]],
            ['images' => [['data_url' => 'data:image/svg+xml;base64,'.base64_encode('<svg/>')]]],
            ['question' => ['prompt' => str_repeat('x', 128 * 1024 + 1)]],
        ] as $changes) {
            $this->failure(fn () => app(OpenAiProvider::class)->review([...$this->context(), ...$changes], $this->settings(), 'invalid-source'), 'invalid_review_context');
        }
        Http::assertNothingSent();
    }

    public function test_graphic_generation_returns_one_validated_raster_and_never_downloads_urls(): void
    {
        Http::fake([OpenAiReviewProvider::IMAGE_ENDPOINT => Http::response($this->imageResponse())]);
        $result = app(OpenAiProvider::class)->generateGraphic('A triangle with three visible sides.', $this->settings(), 'graphic-request-1');

        $this->assertSame(base64_decode(self::PNG), $result->bytes);
        $this->assertSame('image/png', $result->mimeType);
        $this->assertSame('png', $result->extension());
        $this->assertSame('image-model-snapshot', $result->model);
        $this->assertSame(['input_tokens' => 10, 'output_tokens' => 40, 'total_tokens' => 50], $result->usage);
        $this->assertSame('A clear triangle.', $result->revisedPrompt);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->method() === 'POST' && $request->url() === OpenAiReviewProvider::IMAGE_ENDPOINT
                && $body['model'] === 'image-model' && $body['n'] === 1 && $body['quality'] === 'low'
                && $body['size'] === '1024x1024' && $body['output_format'] === 'png'
                && ! isset($body['response_format']) && ! str_contains($request->body(), self::SECRET);
        });
    }

    #[DataProvider('invalidGraphics')]
    public function test_graphics_reject_remote_links_unsupported_files_and_oversize_images(string $case): void
    {
        $payload = $this->imageResponse();
        switch ($case) {
            case 'URL only':
                $payload['data'] = [['url' => 'http://127.0.0.1/private-image']];
                break;
            case 'SVG':
                $payload['data'][0]['b64_json'] = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
                break;
            case 'not base64':
                $payload['data'][0]['b64_json'] = 'not an image!';
                break;
            case 'too large':
                $payload['data'][0]['b64_json'] = base64_encode(str_repeat('x', OpenAiReviewProvider::MAX_GRAPHIC_BYTES + 1));
                break;
            case 'more than one':
                $payload['data'][] = $payload['data'][0];
                break;
            case 'oversize dimensions':
                $image = base64_decode(self::PNG);
                $image = substr_replace($image, pack('N', 5000), 16, 4);
                $payload['data'][0]['b64_json'] = base64_encode($image);
                break;
        }
        Http::fake([OpenAiReviewProvider::IMAGE_ENDPOINT => Http::response($payload)]);
        $failure = $this->failure(fn () => app(OpenAiProvider::class)->generateGraphic('A triangle.', $this->settings(), 'invalid-graphic'), 'invalid_graphic');
        $this->assertSame($payload['usage'], $failure->usage);
        Http::assertSentCount(1);
    }

    public static function invalidGraphics(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'URL only', 'SVG', 'not base64', 'too large', 'more than one', 'oversize dimensions',
        ]);
    }

    public function test_graphic_generation_requires_an_explicit_model_and_bounded_prompt(): void
    {
        $this->failure(fn () => app(OpenAiProvider::class)->generateGraphic('A triangle.', [...$this->settings(), 'image_model' => null], 'no-image-model'), 'configuration_error');
        $this->failure(fn () => app(OpenAiProvider::class)->generateGraphic(str_repeat('x', 4001), $this->settings(), 'large-graphic-brief'), 'invalid_graphic_brief');
        Http::assertNothingSent();
    }

    private function failure(callable $operation, string $code): GenerationFailure
    {
        try {
            $operation();
            $this->fail('Expected a safe provider failure.');
        } catch (GenerationFailure $failure) {
            $this->assertSame($code, $failure->errorCode);
            $this->assertStringNotContainsString(self::SECRET, $failure->getMessage());
            $this->assertNull($failure->getPrevious());

            return $failure;
        }
    }

    private function settings(): array
    {
        return ['api_key' => self::SECRET, 'model' => 'review-model', 'image_model' => 'image-model',
            'max_output_tokens' => 4096, 'web_search_enabled' => true];
    }

    private function question(): array
    {
        return [
            'prompt' => 'Which shape has three sides?', 'answer_type' => 'multiple_choice',
            'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1,
            'exact_answer' => null, 'alternative_answers' => [], 'category' => 'Geometry', 'subcategory' => null,
            'tags' => 'shapes', 'difficulty' => 'easy', 'language' => 'en', 'audience_tags' => ['Families'],
            'education_level' => 'Grade 1', 'country' => 'CA', 'geographic_relevance' => null,
            'time_limit_seconds' => 20, 'recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 200,
        ];
    }

    private function context(): array
    {
        return ['question' => [...$this->question(), 'source' => 'Original source', 'supporting_references' => 'Source notes',
            'licence' => 'Source licence', 'copyright' => 'Original contributor', 'access' => 'free',
            'answer_mode' => 'direct', 'buzzer_delivery' => 'phone', 'prompt_image_ids' => []],
            'checks' => self::CHECKS, 'reference_text' => null, 'images' => []];
    }

    private function document(array $checks = self::CHECKS): array
    {
        $findings = [];
        foreach ($checks as $check) {
            $findings[$check] = ['status' => $check === 'accuracy' ? 'supported' : 'suggestion', 'summary' => 'Review explanation for '.$check.'.'];
        }

        return ['question' => [...$this->question(), 'prompt' => 'Which shape has exactly three sides?'],
            'findings' => $findings, 'references' => [
                ['title' => 'Geometry source', 'url' => 'https://example.test/geometry', 'claim' => 'A triangle has three sides.'],
                ['title' => 'Unverified source', 'url' => 'https://example.test/model-suggestion', 'claim' => 'A model suggestion.'],
            ], 'uncertainties' => [], 'graphic_brief' => 'An original triangle without an answer label.'];
    }

    private function response(?array $document = null, bool $search = true): array
    {
        $output = [];
        if ($search) {
            $output[] = ['type' => 'web_search_call', 'status' => 'completed', 'id' => 'ws_fixture',
                'action' => ['type' => 'search', 'sources' => [['type' => 'url', 'url' => 'https://example.test/geometry']]]];
        }
        $output[] = ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [[
            'type' => 'output_text', 'text' => json_encode($document ?? $this->document()),
            'annotations' => [['type' => 'url_citation', 'title' => 'Geometry source', 'url' => 'https://example.test/geometry',
                'start_index' => 0, 'end_index' => 1]],
        ]]];

        return ['id' => 'resp_review_fixture', 'model' => 'review-model-snapshot', 'status' => 'completed',
            'output' => $output, 'usage' => ['input_tokens' => 140, 'output_tokens' => 240, 'total_tokens' => 380]];
    }

    private function imageResponse(): array
    {
        return ['created' => 100, 'model' => 'image-model-snapshot', 'data' => [['b64_json' => self::PNG, 'revised_prompt' => 'A clear triangle.']],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 40, 'total_tokens' => 50]];
    }
}
