<?php

namespace App\Jobs;

use App\Domain\Questions\CatalogueImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessCatalogueImport implements ShouldQueue
{
    use Queueable;

    // Releases for the shared source rate limit are expected queue attempts.
    public int $tries = 1000;

    public int $maxExceptions = 3;

    public int $timeout = 45;

    public function __construct(public readonly string $batchId) {}

    public function handle(CatalogueImports $imports): void
    {
        $delay = $imports->processBatch($this->batchId);
        if ($delay !== null) {
            $this->release($delay);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(CatalogueImports::class)->pause($this->batchId);
    }
}
