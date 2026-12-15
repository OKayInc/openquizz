<?php

namespace App\Domain\Questions\Providers;

final readonly class GenerationResult
{
    /**
     * @param  array<array>  $rows  Original, structurally checked provider rows.
     * @param  array{input_tokens?: int, output_tokens?: int, total_tokens?: int}  $usage
     */
    public function __construct(
        public array $rows,
        public string $model,
        public ?string $responseId = null,
        public array $usage = [],
    ) {}
}
