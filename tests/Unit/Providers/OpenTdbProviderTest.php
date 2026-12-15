<?php

namespace Tests\Unit\Providers;

use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\OpenTdbClient;
use App\Domain\Questions\Providers\OpenTdbProvider;
use App\Domain\Questions\Providers\RemoteCatalogueProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class OpenTdbProviderTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->travelTo(now()->startOfSecond());
    }

    public function test_registry_exposes_capabilities_without_allowing_config_to_remove_enrichment(): void
    {
        $registry = app(CatalogueProviderRegistry::class);
        $provider = $registry->get('opentdb');
        $this->assertInstanceOf(RemoteCatalogueProvider::class, $provider);
        $this->assertSame(['max_batch_size' => 5], $provider->validateConfig(['max_batch_size' => 5, 'requires_enrichment' => false, 'url' => 'https://example.invalid']));
        $this->assertTrue($provider->requiresEnrichment());
        $this->assertSame(['import'], $registry->descriptors()['opentdb']['capabilities']);
        $this->assertTrue($registry->descriptors()['opentdb']['requires_enrichment']);
        Http::assertNothingSent();
    }

    public function test_decoding_is_rfc3986_once_and_keeps_source_estimates_out_of_manual_metadata(): void
    {
        $provider = app(OpenTdbProvider::class);
        $raw = $this->question('What do café + %20 mean?');
        $raw['category'] = rawurlencode('Science & Nature');
        $candidate = $provider->normalize($raw);

        $this->assertSame('What do café + %20 mean?', $candidate['prompt']);
        $this->assertSame('Three', $candidate['options'][$candidate['correct_option']]);
        $this->assertSame('Science & Nature', $candidate['category']);
        $this->assertNull($candidate['difficulty']);
        $this->assertNull($candidate['country']);
        $this->assertNull($candidate['education_level']);
        $this->assertNull($candidate['time_limit_seconds']);
        $this->assertSame([], $candidate['audience_tags']);
        $this->assertStringContainsString('CC BY-SA 4.0', $candidate['licence']);
        $this->assertSame('medium', $provider->provenance($raw)['source_difficulty']);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0/', $provider->provenance($raw)['licence_url']);
        $this->assertTrue($provider->provenance($raw)['requires_enrichment']);
        $this->assertSame(rawurlencode('What do café + %20 mean?'), $raw['question']);
    }

    public function test_source_fingerprint_and_answer_order_survive_distractor_reordering_and_label_changes(): void
    {
        $provider = app(OpenTdbProvider::class);
        $raw = $this->question();
        $reordered = [...$raw, 'incorrect_answers' => array_reverse($raw['incorrect_answers']), 'difficulty' => 'hard', 'category' => 'Another'];

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $provider->sourceFingerprint($raw));
        $this->assertSame($provider->sourceFingerprint($raw), $provider->sourceFingerprint($reordered));
        $this->assertSame($provider->normalize($raw)['options'], $provider->normalize($reordered)['options']);
        $this->assertNotSame($provider->sourceFingerprint($raw), $provider->sourceFingerprint([...$raw, 'correct_answer' => 'Four']));
        $this->assertNotSame($provider->sourceFingerprint($raw), $provider->sourceFingerprint([...$raw, 'question' => rawurlencode('which number equals 1 + 2?')]));
    }

    public function test_boolean_source_becomes_two_answer_multiple_choice_with_correct_flag_preserved(): void
    {
        $provider = app(OpenTdbProvider::class);
        foreach (['True', 'False'] as $correct) {
            $raw = [...$this->question(), 'type' => 'boolean', 'correct_answer' => $correct, 'incorrect_answers' => [$correct === 'True' ? 'False' : 'True']];
            $candidate = $provider->normalize($raw);
            $this->assertSame('multiple_choice', $candidate['answer_type']);
            $this->assertSame(['False', 'True'], $candidate['options']);
            $this->assertSame($correct, $candidate['options'][$candidate['correct_option']]);
        }
    }

    public function test_malformed_source_row_can_be_identified_and_retained_but_not_normalized(): void
    {
        $provider = app(OpenTdbProvider::class);
        $raw = ['question' => ['unexpected'], 'incorrect_answers' => [['unexpected']], 'category' => 42];
        $this->assertSame(64, strlen($provider->sourceFingerprint($raw)));
        $this->assertNull($provider->provenance($raw)['source_category']);
        $this->expectException(ValidationException::class);
        $provider->normalize($raw);
    }

    public function test_invalid_url_encoding_is_a_row_validation_error(): void
    {
        $this->expectException(ValidationException::class);
        app(OpenTdbProvider::class)->normalize([...$this->question(), 'question' => 'A%broken%question']);
    }

    public function test_session_and_questions_share_the_global_throttle_without_automatic_http_retries(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::sequence()
            ->push(['response_code' => 0, 'token' => self::TOKEN])
            ->push(['response_code' => 0, 'results' => [$this->question()]])]);
        $provider = app(OpenTdbProvider::class);
        $session = $provider->fetchPage(['amount' => 1]);
        $this->assertSame([], $session->rows);
        $this->assertSame(self::TOKEN, $session->state['token']);
        $this->assertSame(6, $session->delaySeconds);

        $waiting = app(OpenTdbProvider::class)->fetchPage(['amount' => 1], $session->state);
        $this->assertSame(6, $waiting->delaySeconds);
        Http::assertSentCount(1);

        $this->travel(6)->seconds();
        $page = $provider->fetchPage(['amount' => 1, 'category' => 17], $session->state);
        $this->assertCount(1, $page->rows);
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://opentdb.com/api.php?')
                && $query['encode'] === 'url3986' && $query['token'] === self::TOKEN && $query['category'] === '17';
        });

        $metadata = app(OpenTdbClient::class)->request('api_category.php');
        $this->assertSame(6, $metadata->delaySeconds);
        Http::assertSentCount(2);
    }

    public function test_concurrent_lock_returns_a_delay_without_making_a_source_request(): void
    {
        $lock = Cache::lock('catalogue:opentdb:request-lock', 60);
        $this->assertTrue($lock->get());
        try {
            $page = app(OpenTdbProvider::class)->fetchPage(['amount' => 1]);
            $this->assertSame(6, $page->delaySeconds);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_insufficient_results_reduce_the_page_size_until_the_source_is_exhausted(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::sequence()->push(['response_code' => 1])->push(['response_code' => 1])]);
        $provider = app(OpenTdbProvider::class);
        $page = $provider->fetchPage(['amount' => 3], ['token' => self::TOKEN]);
        $this->assertSame(1, $page->state['page_size']);
        $this->assertSame(6, $page->delaySeconds);
        $this->travel(6)->seconds();
        $empty = $provider->fetchPage(['amount' => 3], $page->state);
        $this->assertTrue($empty->exhausted);
        $this->assertSame('no_results', $empty->errorCode);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'amount=1&'));
    }

    public function test_expired_token_is_reacquired_and_an_exhausted_token_is_not_reset(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::sequence()
            ->push(['response_code' => 3])
            ->push(['response_code' => 0, 'token' => str_repeat('f', 64)])
            ->push(['response_code' => 4])]);
        $provider = app(OpenTdbProvider::class);
        $expired = $provider->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertArrayNotHasKey('token', $expired->state);
        $this->assertSame(1, $expired->state['token_renewals']);
        $this->travel(6)->seconds();
        $renewed = $provider->fetchPage(['amount' => 1], $expired->state);
        $this->assertSame(str_repeat('f', 64), $renewed->state['token']);
        $this->travel(6)->seconds();
        $exhausted = $provider->fetchPage(['amount' => 1], $renewed->state);
        $this->assertTrue($exhausted->exhausted);
        $this->assertSame('source_exhausted', $exhausted->errorCode);
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'command=reset'));
    }

    public function test_repeated_expired_sessions_stop_instead_of_retrying_forever(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::response(['response_code' => 3])]);
        $page = app(OpenTdbProvider::class)->fetchPage(['amount' => 1], ['token' => self::TOKEN, 'token_renewals' => 2]);
        $this->assertSame('invalid_session', $page->errorCode);
        $this->assertNull($page->delaySeconds);
    }

    public function test_source_rate_limit_delays_other_workers_and_endpoints_too(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::response(['response_code' => 5])]);
        $limited = app(OpenTdbProvider::class)->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame(30, $limited->delaySeconds);
        $this->assertSame('rate_limited', $limited->errorCode);
        $this->travel(6)->seconds();
        $other = app(OpenTdbClient::class)->request('api_category.php');
        $this->assertSame(24, $other->delaySeconds);
        Http::assertSentCount(1);
    }

    public function test_http_retry_after_is_bounded_and_applies_globally(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::response([], 429, ['Retry-After' => '3600'])]);
        $page = app(OpenTdbProvider::class)->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame(300, $page->delaySeconds);
        $this->assertSame(300, app(OpenTdbClient::class)->request('api_count_global.php')->delaySeconds);
        Http::assertSentCount(1);
    }

    public function test_failed_connection_is_sanitized_and_does_not_reveal_session_tokens(): void
    {
        Http::fake(function (): never {
            throw new ConnectionException('Connection failed with token='.self::TOKEN);
        });
        $page = app(OpenTdbProvider::class)->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame('source_unavailable', $page->errorCode);
        $this->assertSame(30, $page->delaySeconds);
        $this->assertStringNotContainsString(self::TOKEN, $page->errorMessage);
        $this->assertStringNotContainsString('token=', $page->errorMessage);
    }

    public function test_redirects_invalid_json_and_large_payloads_do_not_produce_question_rows(): void
    {
        Http::fake(['https://opentdb.com/*' => Http::sequence()
            ->push('', 302, ['Location' => 'https://example.invalid/'])
            ->push('not JSON')
            ->push(str_repeat('x', OpenTdbClient::MAX_RESPONSE_BYTES + 1))]);
        $provider = app(OpenTdbProvider::class);
        $redirect = $provider->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame('source_http_error', $redirect->errorCode);
        $this->assertNull($redirect->delaySeconds);
        $this->travel(6)->seconds();
        $invalid = $provider->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame('invalid_response', $invalid->errorCode);
        $this->travel(6)->seconds();
        $oversize = $provider->fetchPage(['amount' => 1], ['token' => self::TOKEN]);
        $this->assertSame('response_too_large', $oversize->errorCode);
        $this->assertSame([], $oversize->rows);
        Http::assertSentCount(3);
    }

    public function test_arbitrary_endpoints_are_rejected_before_network_access(): void
    {
        $this->expectException(LogicException::class);
        app(OpenTdbClient::class)->request('https://example.invalid/');
    }

    public function test_source_filters_are_validated_without_fetching_remote_categories(): void
    {
        $provider = app(OpenTdbProvider::class);
        $this->assertCount(24, OpenTdbProvider::categories());
        $this->assertSame(['amount' => 50, 'category' => null], $provider->validateParameters(['amount' => 50, 'category' => '', 'url' => 'https://example.invalid/']));
        Http::assertNothingSent();
        $this->expectException(ValidationException::class);
        $provider->validateParameters(['amount' => 51, 'category' => 999]);
    }

    private function question(string $prompt = 'Which number equals 1 + 2?'): array
    {
        return [
            'type' => 'multiple',
            'difficulty' => 'medium',
            'category' => rawurlencode('Science: Mathematics'),
            'question' => rawurlencode($prompt),
            'correct_answer' => 'Three',
            'incorrect_answers' => ['One', 'Two', 'Four'],
        ];
    }
}
