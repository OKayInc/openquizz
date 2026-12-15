<?php

namespace App\Domain\Questions\Providers;

use SensitiveParameter;

/** Billable generation has its own durable job; it is never an import-page retry. */
interface GenerationCatalogueProvider extends CatalogueProvider
{
    public function generate(array $brief, #[SensitiveParameter] array $settings, string $requestId): GenerationResult;
}
