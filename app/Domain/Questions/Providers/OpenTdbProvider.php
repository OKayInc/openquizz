<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OpenTdbProvider implements RemoteCatalogueProvider
{
    private const SOURCE = 'Open Trivia Database (OpenTDB)';

    private const SOURCE_URL = 'https://opentdb.com';

    private const LICENCE = 'CC BY-SA 4.0';

    private const LICENCE_URL = 'https://creativecommons.org/licenses/by-sa/4.0/';

    public function __construct(private readonly OpenTdbClient $client) {}

    public function id(): string
    {
        return 'opentdb';
    }

    public function name(): string
    {
        return 'Open Trivia Database';
    }

    public function version(): string
    {
        return '1';
    }

    public function capabilities(): array
    {
        return [ProviderCapability::Import];
    }

    public function requiresEnrichment(): bool
    {
        return true;
    }

    public function defaultConfig(): array
    {
        return ['max_batch_size' => 500];
    }

    public function validateConfig(array $config): array
    {
        return Validator::make(array_replace($this->defaultConfig(), $config), [
            'max_batch_size' => ['required', 'integer', 'min:1', 'max:1000'],
        ])->validate();
    }

    public function maxPageSize(): int
    {
        return 50;
    }

    public function validateParameters(array $parameters): array
    {
        foreach (['category', 'difficulty', 'type'] as $optional) {
            if (($parameters[$optional] ?? null) === '') {
                $parameters[$optional] = null;
            }
        }

        $data = Validator::make($parameters, [
            'amount' => ['required', 'integer', 'min:1', 'max:'.$this->maxPageSize()],
            'category' => ['nullable', 'integer', Rule::in(array_keys(self::categories()))],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'type' => ['nullable', Rule::in(['multiple', 'boolean'])],
        ])->validate();
        $data['amount'] = (int) $data['amount'];
        if (isset($data['category'])) {
            $data['category'] = (int) $data['category'];
        }

        return $data;
    }

    public function fetchPage(array $parameters, array $state = []): ProviderPage
    {
        $parameters = $this->validateParameters($parameters);
        $token = $state['token'] ?? null;
        if (! is_string($token) || ! preg_match('/\A[A-Za-z0-9]{32,128}\z/', $token)) {
            unset($state['token']);
            $response = $this->client->request('api_token.php', ['command' => 'request']);
            if ($response->payload === null) {
                return $this->waitingPage($response, $state);
            }
            if (($response->payload['response_code'] ?? null) === 5) {
                return $this->rateLimited($state);
            }
            $token = $response->payload['token'] ?? null;
            if (($response->payload['response_code'] ?? null) !== 0 || ! is_string($token)
                || ! preg_match('/\A[A-Za-z0-9]{32,128}\z/', $token)) {
                return new ProviderPage(state: $state, errorCode: 'invalid_session', errorMessage: 'OpenTDB could not create an import session.');
            }
            $state['token'] = $token;

            return new ProviderPage(state: $state, delaySeconds: OpenTdbClient::INTERVAL_SECONDS);
        }
        if (isset($state['page_size'])) {
            $parameters['amount'] = min((int) $parameters['amount'], max(1, min(50, (int) $state['page_size'])));
        }
        $parameters = array_filter($parameters, fn (mixed $value): bool => $value !== null && $value !== '');
        $response = $this->client->request('api.php', [...$parameters, 'encode' => 'url3986', 'token' => $token]);
        if ($response->payload === null) {
            return $this->waitingPage($response, $state);
        }
        $payload = $response->payload;
        if (! is_int($payload['response_code'] ?? null) || ! in_array($payload['response_code'], range(0, 5), true)) {
            return new ProviderPage(state: $state, errorCode: 'invalid_response', errorMessage: 'OpenTDB returned an unsupported response code.');
        }
        switch ($payload['response_code'] ?? null) {
            case 0:
                $rows = $payload['results'] ?? null;
                if (! is_array($rows) || ! array_is_list($rows) || count($rows) > (int) $parameters['amount']
                    || count(array_filter($rows, 'is_array')) !== count($rows)) {
                    return new ProviderPage(state: $state, errorCode: 'invalid_response', errorMessage: 'OpenTDB returned an unsupported question list.');
                }

                return new ProviderPage(rows: $rows, state: $state, delaySeconds: $rows === [] ? null : OpenTdbClient::INTERVAL_SECONDS, exhausted: $rows === []);
            case 1:
                if ((int) $parameters['amount'] > 1) {
                    $state['page_size'] = max(1, intdiv((int) $parameters['amount'], 2));

                    return new ProviderPage(state: $state, delaySeconds: OpenTdbClient::INTERVAL_SECONDS);
                }

                return new ProviderPage(state: $state, exhausted: true, errorCode: 'no_results', errorMessage: 'OpenTDB has no further questions for the selected filters.');
            case 2:
                return new ProviderPage(state: $state, errorCode: 'invalid_parameters', errorMessage: 'OpenTDB rejected the import parameters. Check the selected filters.');
            case 3:
                unset($state['token']);
                $state['token_renewals'] = (int) ($state['token_renewals'] ?? 0) + 1;
                if ($state['token_renewals'] > 2) {
                    return new ProviderPage(state: $state, errorCode: 'invalid_session', errorMessage: 'OpenTDB could not restore the import session.');
                }

                return new ProviderPage(state: $state, delaySeconds: OpenTdbClient::INTERVAL_SECONDS);
            case 4:
                return new ProviderPage(state: $state, exhausted: true, errorCode: 'source_exhausted', errorMessage: 'All available questions in this OpenTDB session have been retrieved.');
            case 5:
                return $this->rateLimited($state);
            default:
                return new ProviderPage(state: $state, errorCode: 'invalid_response', errorMessage: 'OpenTDB returned an unsupported response code.');
        }
    }

    public function normalize(array $raw): array
    {
        $data = Validator::make($raw, [
            'type' => ['required', Rule::in(['multiple', 'boolean'])],
            'difficulty' => ['required', Rule::in(['easy', 'medium', 'hard'])],
            'category' => ['required', 'string', 'max:2000'],
            'question' => ['required', 'string', 'max:40000'],
            'correct_answer' => ['required', 'string', 'max:12000'],
            'incorrect_answers' => ['required', 'array', 'list', 'min:1', 'max:7'],
            'incorrect_answers.*' => ['required', 'string', 'max:12000'],
        ])->validate();
        if (count($data['incorrect_answers']) !== ($data['type'] === 'boolean' ? 1 : 3)) {
            throw ValidationException::withMessages(['incorrect_answers' => 'The source answer count does not match its question type.']);
        }
        $question = $this->decode($data['question']);
        $answer = $this->decode($data['correct_answer']);
        $incorrect = array_map($this->decode(...), $data['incorrect_answers']);
        if ($data['type'] === 'boolean') {
            if (! in_array($answer, ['True', 'False'], true) || $incorrect !== [$answer === 'True' ? 'False' : 'True']) {
                throw ValidationException::withMessages(['correct_answer' => 'A true/false source question must provide one True and one False answer.']);
            }
            $options = ['False', 'True'];
            $correct = array_search($answer, $options, true);
        } else {
            $fingerprint = $this->sourceFingerprint($raw);
            $options = [$answer, ...$incorrect];
            usort($options, fn (string $left, string $right): int => strcmp(hash('sha256', $fingerprint."\0".$left), hash('sha256', $fingerprint."\0".$right)) ?: strcmp($left, $right));
            $correct = array_search($answer, $options, true);
        }

        return [
            'prompt' => $question,
            'answer_type' => 'multiple_choice',
            'options' => $options,
            'correct_option' => $correct,
            'category' => $this->decode($data['category']),
            'difficulty' => null,
            'language' => 'en',
            'country' => null,
            'education_level' => null,
            'audience_tags' => [],
            'source' => self::SOURCE.' — '.self::SOURCE_URL,
            'licence' => self::LICENCE.' — '.self::LICENCE_URL,
            'copyright' => 'Open Trivia Database contributors',
            'access' => 'free',
            'supporting_references' => null,
            'time_limit_seconds' => null,
            'recommended_correct_points' => null,
            'recommended_incorrect_penalty' => null,
        ];
    }

    public function sourceFingerprint(array $raw): string
    {
        $incorrect = $raw['incorrect_answers'] ?? null;
        if (is_array($incorrect)) {
            $incorrect = array_map($this->identityValue(...), $incorrect);
            if (count(array_filter($incorrect, 'is_string')) === count($incorrect)) {
                sort($incorrect, SORT_STRING);
            }
        }

        return hash('sha256', json_encode([
            $this->identityValue($raw['question'] ?? null),
            $this->identityValue($raw['correct_answer'] ?? null),
            $incorrect,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function provenance(array $raw): array
    {
        return [
            'provider' => $this->id(),
            'provider_version' => $this->version(),
            'source' => self::SOURCE,
            'source_url' => self::SOURCE_URL,
            'licence' => self::LICENCE,
            'licence_url' => self::LICENCE_URL,
            'source_category' => is_string($raw['category'] ?? null) ? $this->identityValue($raw['category']) : null,
            'source_difficulty' => is_string($raw['difficulty'] ?? null) ? $raw['difficulty'] : null,
            'source_type' => is_string($raw['type'] ?? null) ? $raw['type'] : null,
            'encoding' => 'url3986',
            'requires_enrichment' => true,
            'transformations' => ['Decoded RFC 3986 text', 'Mapped answer type', 'Deterministically ordered answer options'],
        ];
    }

    /** Snapshot of the official category endpoint, checked 2026-12-14. No network on GET. */
    public static function categories(): array
    {
        return [
            9 => 'General Knowledge', 10 => 'Entertainment: Books', 11 => 'Entertainment: Film',
            12 => 'Entertainment: Music', 13 => 'Entertainment: Musicals & Theatres', 14 => 'Entertainment: Television',
            15 => 'Entertainment: Video Games', 16 => 'Entertainment: Board Games', 17 => 'Science & Nature',
            18 => 'Science: Computers', 19 => 'Science: Mathematics', 20 => 'Mythology', 21 => 'Sports',
            22 => 'Geography', 23 => 'History', 24 => 'Politics', 25 => 'Art', 26 => 'Celebrities',
            27 => 'Animals', 28 => 'Vehicles', 29 => 'Entertainment: Comics', 30 => 'Science: Gadgets',
            31 => 'Entertainment: Japanese Anime & Manga', 32 => 'Entertainment: Cartoon & Animations',
        ];
    }

    private function decode(string $value): string
    {
        if (preg_match('/%(?![0-9a-f]{2})/i', $value)) {
            throw ValidationException::withMessages(['row' => 'The source contains invalid RFC 3986 text.']);
        }
        $decoded = rawurldecode($value);
        if (! mb_check_encoding($decoded, 'UTF-8') || str_contains($decoded, "\0")) {
            throw ValidationException::withMessages(['row' => 'The source text must be UTF-8 without null bytes.']);
        }

        return $decoded;
    }

    private function identityValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $decoded = rawurldecode($value);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $value;
    }

    private function waitingPage(OpenTdbResponse $response, array $state): ProviderPage
    {
        return new ProviderPage(state: $state, delaySeconds: $response->delaySeconds, errorCode: $response->errorCode, errorMessage: $response->errorMessage);
    }

    private function rateLimited(array $state): ProviderPage
    {
        return new ProviderPage(state: $state, delaySeconds: 30, errorCode: 'rate_limited', errorMessage: 'OpenTDB is rate limited. The import will retry after a delay.');
    }
}
