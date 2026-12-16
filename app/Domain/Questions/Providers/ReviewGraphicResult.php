<?php

namespace App\Domain\Questions\Providers;

/** Validated raster bytes are stored privately by the review workflow. */
final readonly class ReviewGraphicResult
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public string $model,
        public ?string $responseId = null,
        public array $usage = [],
        public ?string $revisedPrompt = null,
    ) {}

    public function extension(): string
    {
        return match ($this->mimeType) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => throw new \LogicException('Review graphics must be supported raster images.'),
        };
    }
}
