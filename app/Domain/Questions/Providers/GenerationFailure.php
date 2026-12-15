<?php

namespace App\Domain\Questions\Providers;

use RuntimeException;

/** Only fixed public messages belong here; never attach HTTP exceptions or bodies. */
final class GenerationFailure extends RuntimeException
{
    /** @param array{input_tokens?: int, output_tokens?: int, total_tokens?: int} $usage */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
        public readonly bool $outcomeUnknown = false,
        public readonly array $usage = [],
    ) {
        parent::__construct($message);
    }
}
