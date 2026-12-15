<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use JsonException;
use LengthException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** Every source endpoint shares one lock and request clock across queue workers. */
final class OpenTdbClient
{
    public const INTERVAL_SECONDS = 6;

    public const MAX_RESPONSE_BYTES = 1024 * 1024;

    private const LOCK_KEY = 'catalogue:opentdb:request-lock';

    private const NEXT_KEY = 'catalogue:opentdb:next-request';

    public function request(string $endpoint, array $query = []): OpenTdbResponse
    {
        if (! in_array($endpoint, ['api.php', 'api_token.php', 'api_category.php', 'api_count.php', 'api_count_global.php'], true)) {
            throw new LogicException('The OpenTDB endpoint must be a registered source endpoint.');
        }
        $lock = Cache::lock(self::LOCK_KEY, 60);
        if (! $lock->get()) {
            return new OpenTdbResponse(delaySeconds: self::INTERVAL_SECONDS);
        }
        try {
            $remaining = (int) Cache::get(self::NEXT_KEY, 0) - now()->getTimestamp();
            if ($remaining > 0) {
                return new OpenTdbResponse(delaySeconds: $remaining);
            }
            $this->defer(self::INTERVAL_SECONDS);
            try {
                $url = 'https://opentdb.com/'.$endpoint;
                if ($query !== []) {
                    $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
                }
                $deadline = microtime(true) + 15;
                $response = Http::acceptJson()->connectTimeout(5)->timeout(15)->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                    'read_timeout' => 5,
                    'on_headers' => function (ResponseInterface $response): void {
                        if ((int) $response->getHeaderLine('Content-Length') > self::MAX_RESPONSE_BYTES) {
                            throw new LengthException('Source response exceeds the configured limit.');
                        }
                    },
                ])->get($url);
                if ($response->status() === 429) {
                    $header = (string) $response->header('Retry-After');
                    $delay = ctype_digit($header) ? max(30, min(300, (int) $header)) : 30;
                    $this->defer($delay);

                    return new OpenTdbResponse(delaySeconds: $delay, errorCode: 'rate_limited', errorMessage: 'OpenTDB is rate limited. The import will retry after a delay.');
                }
                if (! $response->successful()) {
                    $retry = $response->serverError() ? 30 : null;
                    if ($retry !== null) {
                        $this->defer($retry);
                    }

                    return new OpenTdbResponse(delaySeconds: $retry, errorCode: 'source_http_error', errorMessage: 'OpenTDB could not complete the request.');
                }
                $stream = $response->toPsrResponse()->getBody();
                $body = '';
                while (! $stream->eof() && strlen($body) <= self::MAX_RESPONSE_BYTES) {
                    if (microtime(true) > $deadline) {
                        throw new LengthException('Source response did not complete within the time limit.');
                    }
                    $chunk = $stream->read(min(8192, self::MAX_RESPONSE_BYTES + 1 - strlen($body)));
                    if ($chunk === '' && ! $stream->eof()) {
                        throw new LengthException('Source response did not complete.');
                    }
                    $body .= $chunk;
                }
                $stream->close();
                if (strlen($body) > self::MAX_RESPONSE_BYTES) {
                    return new OpenTdbResponse(errorCode: 'response_too_large', errorMessage: 'OpenTDB returned a response larger than the supported limit.');
                }
                $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($payload) || array_is_list($payload)) {
                    return new OpenTdbResponse(errorCode: 'invalid_response', errorMessage: 'OpenTDB returned an unsupported response.');
                }
                if (($payload['response_code'] ?? null) === 5) {
                    $this->defer(30);
                }

                return new OpenTdbResponse(payload: $payload);
            } catch (JsonException) {
                return new OpenTdbResponse(errorCode: 'invalid_response', errorMessage: 'OpenTDB returned invalid JSON.');
            } catch (Throwable) {
                // HTTP exception messages can contain the query's session token.
                $this->defer(30);

                return new OpenTdbResponse(delaySeconds: 30, errorCode: 'source_unavailable', errorMessage: 'OpenTDB is temporarily unavailable. The import will retry after a delay.');
            }
        } finally {
            $lock->release();
        }
    }

    private function defer(int $seconds): void
    {
        Cache::put(self::NEXT_KEY, now()->getTimestamp() + $seconds, now()->addMinutes(10));
    }
}
