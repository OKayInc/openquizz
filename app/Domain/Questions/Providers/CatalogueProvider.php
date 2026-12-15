<?php

namespace App\Domain\Questions\Providers;

interface CatalogueProvider
{
    public function id(): string;

    public function name(): string;

    public function version(): string;

    /** @return array<ProviderCapability> */
    public function capabilities(): array;

    public function requiresEnrichment(): bool;

    public function defaultConfig(): array;

    public function validateConfig(array $config): array;

    /** Produce question-form values; the shared question validators still run. */
    public function normalize(array $raw): array;

    /** SHA-256 of original source content, before review or enrichment. */
    public function sourceFingerprint(array $raw): string;

    public function provenance(array $raw): array;
}
