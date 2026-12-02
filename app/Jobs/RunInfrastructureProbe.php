<?php

namespace App\Jobs;

use App\Events\InfrastructureProbeCompleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunInfrastructureProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 15;

    public int $backoff = 2;

    public function __construct(public readonly string $probeId) {}

    public function handle(): void
    {
        if (! app()->environment('local') || ! config('trivia.diagnostics_enabled')) {
            return;
        }
        InfrastructureProbeCompleted::dispatch($this->probeId, now()->toIso8601String());
    }
}
