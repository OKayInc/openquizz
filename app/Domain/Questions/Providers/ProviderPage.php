<?php

namespace App\Domain\Questions\Providers;

/** A queued importer persists state and releases itself when a delay is returned. */
final readonly class ProviderPage
{
    public function __construct(
        public array $rows = [],
        public array $state = [],
        public ?int $delaySeconds = null,
        public bool $exhausted = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}
}
