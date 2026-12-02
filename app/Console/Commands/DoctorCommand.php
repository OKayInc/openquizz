<?php

namespace App\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'trivia:doctor';

    protected $description = 'Check the M0 database, Redis, and infrastructure configuration';

    public function handle(): int
    {
        $failed = false;
        $check = function (string $name, Closure $probe) use (&$failed): void {
            try {
                $probe();
                $this->info('[PASS] '.$name);
            } catch (Throwable $error) {
                $failed = true;
                $this->error('[FAIL] '.$name.' ('.$error::class.')');
            }
        };
        $check('Database and migrations', function (): void {
            DB::select('select 1');
            foreach (['users', 'trivia_events', 'event_hosts', 'failed_jobs', 'sessions'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException('Missing migration.');
                }
            }
        });
        $check('Redis connection', fn () => Redis::connection()->ping());
        $check('Redis cache read/write', function (): void {
            $cache = Cache::store('redis');
            $key = 'm0-doctor:'.Str::uuid();
            try {
                $cache->put($key, 'ready', 30);
                if ($cache->get($key) !== 'ready') {
                    throw new RuntimeException('Redis round trip failed.');
                }
            } finally {
                $cache->forget($key);
            }
        });
        $check('Redis queue configuration', function (): void {
            if (config('queue.default') !== 'redis' || ! config('queue.connections.redis.after_commit')) {
                throw new RuntimeException('Expected a Redis queue with after_commit enabled.');
            }
        });
        $check('Reverb configuration', function (): void {
            if (config('broadcasting.default') !== 'reverb') {
                throw new RuntimeException('Expected Reverb.');
            }
            foreach (['key', 'secret', 'app_id'] as $field) {
                if (! config('broadcasting.connections.reverb.'.$field)) {
                    throw new RuntimeException('Missing Reverb configuration.');
                }
            }
        });
        $this->line('Run the home-page delivery check or npm run smoke to verify a running queue worker and WebSocket delivery.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
