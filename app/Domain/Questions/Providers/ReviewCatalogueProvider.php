<?php

namespace App\Domain\Questions\Providers;

use SensitiveParameter;

/** Review and illustration calls require separate, explicit billable consent. */
interface ReviewCatalogueProvider extends CatalogueProvider
{
    public function review(#[SensitiveParameter] array $context, #[SensitiveParameter] array $settings, string $requestId): ReviewResult;

    public function generateGraphic(#[SensitiveParameter] string $prompt, #[SensitiveParameter] array $settings, string $requestId): ReviewGraphicResult;
}
