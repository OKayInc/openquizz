<?php

namespace App\Jobs;

use App\Domain\Questions\CatalogueReviews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessCatalogueReviewGraphic implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $maxExceptions = 1;

    public int $timeout = 55;

    public function __construct(public readonly string $reviewId) {}

    public function handle(CatalogueReviews $reviews): void
    {
        $delay = $reviews->processGraphic($this->reviewId);
        if ($delay !== null) {
            $this->release($delay);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(CatalogueReviews::class)->interrupted($this->reviewId, true);
    }
}
