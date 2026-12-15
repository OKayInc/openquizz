<?php

namespace App\Jobs;

use App\Domain\Questions\CatalogueGenerations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessCatalogueGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $maxExceptions = 1;

    public int $timeout = 55;

    public function __construct(public readonly string $generationId) {}

    public function handle(CatalogueGenerations $generations): void
    {
        $delay = $generations->process($this->generationId);
        if ($delay !== null) {
            $this->release($delay);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(CatalogueGenerations::class)->interrupted($this->generationId);
    }
}
