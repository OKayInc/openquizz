<?php

namespace App\Domain\Questions\Providers;

final readonly class OpenTdbResponse
{
    public function __construct(
        public ?array $payload = null,
        public ?int $delaySeconds = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}
}
