<?php

namespace App\Domain\Questions\Providers;

/** A proposal with evidence, never a publication or human-approval decision. */
final readonly class ReviewResult
{
    public function __construct(
        public array $question,
        public array $findings,
        public array $evidence,
        public array $uncertainties,
        public ?string $graphicBrief,
        public string $model,
        public ?string $responseId = null,
        public array $usage = [],
    ) {}

    public function toArray(): array
    {
        return [
            'question' => $this->question,
            'findings' => $this->findings,
            'evidence' => $this->evidence,
            'uncertainties' => $this->uncertainties,
            'graphic_brief' => $this->graphicBrief,
            'model' => $this->model,
            'response_id' => $this->responseId,
            'usage' => $this->usage,
        ];
    }
}
