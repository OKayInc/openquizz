<?php

namespace App\Console\Commands;

use App\Domain\Events\EventReadiness;
use App\Domain\Events\EventState;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AuditContentCommand extends Command
{
    protected $signature = 'trivia:audit-content';

    protected $description = 'Read-only audit of event readiness and private media integrity';

    public function handle(EventReadiness $readiness): int
    {
        $this->line('Run with event editing and workers stopped for a consistent snapshot. No records or files are modified.');
        $failed = false;
        $drafts = 0;
        $incomplete = 0;
        $scheduled = 0;

        try {
            foreach (TriviaEvent::query()->lazyById(100) as $event) {
                $state = EventState::tryFrom((string) $event->getRawOriginal('state'));
                if ($state === null) {
                    $this->error('[FAIL] Invalid event state: '.$event->id);
                    $failed = true;

                    continue;
                }
                if ($state === EventState::Draft) {
                    $drafts++;
                    if ($readiness->inspect($event)['issues'] !== []) {
                        $incomplete++;
                    }
                } elseif ($state === EventState::Scheduled) {
                    $scheduled++;
                    $issues = $readiness->inspect($event)['issues'];
                    if ($event->published_at === null) {
                        $issues[] = 'Publication timestamp is missing.';
                    }
                    foreach ($issues as $issue) {
                        $this->error('[FAIL] Scheduled event '.$event->id.': '.$issue);
                        $failed = true;
                    }
                }
            }

            $this->line("Drafts: {$drafts}; incomplete drafts (allowed): {$incomplete}; scheduled: {$scheduled}.");

            $disk = Storage::disk(QuestionMedia::DISK);
            $references = [];
            $mediaCount = 0;
            $rows = [
                DB::table('catalogue_media')->select('id', 'path', 'mime', 'size_bytes', 'sha256')->lazyById(100),
                DB::table('question_images')->select('id', 'path', 'mime', 'size_bytes', 'sha256')->lazyById(100),
                DB::table('question_options')->whereNotNull('image_path')
                    ->selectRaw('id, image_path as path, image_mime as mime, image_size_bytes as size_bytes, image_sha256 as sha256')->lazyById(100),
            ];
            if (Schema::hasColumn('catalogue_review_requests', 'graphic_path')) {
                $rows[] = DB::table('catalogue_review_requests')->whereNotNull('graphic_path')
                    ->selectRaw('id, graphic_path as path, graphic_mime as mime, graphic_size_bytes as size_bytes, graphic_sha256 as sha256')->lazyById(100);
            }

            foreach ($rows as $kind => $items) {
                foreach ($items as $item) {
                    $mediaCount++;
                    $reference = ['Catalogue image ', 'Question image ', 'Option image ', 'Review image '][$kind].$item->id;
                    $path = (string) $item->path;

                    if (isset($references[$path])) {
                        $this->error('[FAIL] Shared media path: '.$reference.' and '.$references[$path]);
                        $failed = true;
                    }
                    $references[$path] = $reference;

                    $extension = match ($item->mime) {
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                        default => null,
                    };
                    if ($extension === null
                        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.'.preg_quote($extension, '/').'\z/', $path) !== 1
                        || $item->size_bytes < 1 || $item->size_bytes > 2097152
                        || preg_match('/\A[0-9a-f]{64}\z/', (string) $item->sha256) !== 1) {
                        $this->error('[FAIL] Invalid media metadata: '.$reference);
                        $failed = true;

                        continue;
                    }

                    try {
                        if (! $disk->exists($path)) {
                            throw new RuntimeException('missing file');
                        }
                        if ($disk->size($path) !== (int) $item->size_bytes) {
                            throw new RuntimeException('size mismatch');
                        }
                        $stream = $disk->readStream($path);
                        if (! is_resource($stream)) {
                            throw new RuntimeException('unreadable file');
                        }
                        try {
                            $hash = hash_init('sha256');
                            $bytes = hash_update_stream($hash, $stream);
                            $digest = hash_final($hash);
                        } finally {
                            fclose($stream);
                        }
                        if ($bytes !== (int) $item->size_bytes || ! hash_equals($item->sha256, $digest)) {
                            throw new RuntimeException('checksum mismatch');
                        }
                    } catch (Throwable $exception) {
                        // Report only fixed diagnostics, never file content or answer keys.
                        $reason = in_array($exception->getMessage(), ['missing file', 'size mismatch', 'unreadable file', 'checksum mismatch'], true)
                            ? $exception->getMessage()
                            : 'storage read failed';
                        $this->error('[FAIL] '.$reference.': '.$reason);
                        $failed = true;
                    }
                }
            }

            $orphans = 0;
            foreach ($disk->allFiles() as $path) {
                if (! isset($references[$path])) {
                    $orphans++;
                    // JSON escapes control characters in unexpected filenames.
                    $this->warn('[WARN] Unreferenced private file: '.json_encode($path, JSON_INVALID_UTF8_SUBSTITUTE));
                    $failed = true;
                }
            }

            $this->line("Media references: {$mediaCount}; unreferenced files: {$orphans}.");
        } catch (Throwable $exception) {
            $this->error('[FAIL] Content audit could not finish ('.$exception::class.'). Check migrations and storage.');

            return self::FAILURE;
        }

        if ($failed) {
            $this->error('Content audit found issues. Restore or reconcile media from a backup; do not delete files automatically.');

            return self::FAILURE;
        }

        $this->info('[PASS] Content audit completed without blocking issues.');

        return self::SUCCESS;
    }
}
