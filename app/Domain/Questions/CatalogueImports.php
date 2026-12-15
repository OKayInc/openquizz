<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Questions\Providers\CatalogueProvider;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\FileCatalogueProvider;
use App\Domain\Questions\Providers\GenerationCatalogueProvider;
use App\Domain\Questions\Providers\RemoteCatalogueProvider;
use App\Jobs\ProcessCatalogueImport;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

/** Source retrieval and staging never write the live question catalogue. */
final class CatalogueImports
{
    public function __construct(
        private CatalogueProviderRegistry $registry,
        private CatalogueProviderSettings $settings,
        private ManageCatalogue $catalogue,
    ) {}

    public function authorize(User $actor): void
    {
        $actor = User::query()->findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);
    }

    public function query(User $actor): Builder
    {
        $this->authorize($actor);

        return CatalogueImportBatch::query()->where('user_id', $actor->id);
    }

    public function find(User $actor, string $batchId): CatalogueImportBatch
    {
        $actor = $this->freshActor($actor, false, true);

        return $this->query($actor)->findOrFail($batchId);
    }

    public function startFile(User $actor, string $providerId, UploadedFile $file, array $input): CatalogueImportBatch
    {
        $this->freshActor($actor, false, true);
        $provider = $this->registry->get($providerId);
        if (! $provider instanceof FileCatalogueProvider) {
            throw ValidationException::withMessages(['provider_id' => 'Choose a file import provider.']);
        }
        $submission = $this->submission($input);
        $config = $this->settings->enabled($provider)->config;
        $rows = $provider->parse($file, $config['max_batch_size'], $config['max_file_kib'] ?? 2048);
        $filename = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?? 'upload', 0, 255);
        $checksum = hash_file('sha256', $file->getPathname());
        abort_unless(is_string($checksum), 422, 'The uploaded file could not be read.');
        $hash = $this->requestHash([$providerId, $filename, $checksum]);

        return DB::transaction(function () use ($actor, $provider, $rows, $submission, $hash, $filename, $checksum): CatalogueImportBatch {
            $actor = $this->freshActor($actor, true, true);
            $setting = $this->settings->enabled($provider, true);
            if ($existing = $this->replay($actor, $submission, $hash)) {
                return $existing;
            }
            if (count($rows) > $setting->config['max_batch_size']) {
                throw ValidationException::withMessages(['file' => 'The provider batch limit changed. Upload fewer questions.']);
            }
            $batch = $this->newBatch($actor, $provider, $submission, $hash, count($rows));
            $batch->source_filename = $filename;
            $batch->source_checksum = $checksum;
            $batch->status = 'running';
            $batch->started_at = now();
            $batch->save();
            $this->stageRows($actor, $provider, $batch, $rows);
            $batch->status = 'complete';
            $batch->completed_at = now();
            $batch->save();
            AuditLog::record('catalogue.import.staged', $actor);

            return $batch;
        }, 3);
    }

    /** JSON integrations use the same bounded parser and staging rules as uploaded files. */
    public function startJson(User $actor, array $questions, array $input): CatalogueImportBatch
    {
        $this->freshActor($actor, false, true);
        Validator::make(['questions' => $questions], [
            'questions' => ['required', 'array', 'list', 'min:1', 'max:1000'],
        ])->validate();
        try {
            $contents = json_encode(['questions' => $this->canonicalJson($questions)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
        } catch (JsonException) {
            throw ValidationException::withMessages(['questions' => 'Provide valid UTF-8 JSON with a nesting depth below 32.']);
        }
        if (strlen($contents) > 2048 * 1024) {
            throw ValidationException::withMessages(['questions' => 'The encoded question list must not exceed 2048 KiB.']);
        }
        $path = tempnam(sys_get_temp_dir(), 'catalogue-json-');
        abort_unless(is_string($path), 500);
        try {
            abort_unless(file_put_contents($path, $contents) === strlen($contents), 500);
            // This is a server-created, private temporary file, not a browser upload.
            // The final flag permits Symfony to read it without is_uploaded_file().
            $file = new UploadedFile($path, 'api-questions.json', 'application/json', null, true);

            return $this->startFile($actor, 'json', $file, $input);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function canonicalJson(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalJson($item);
            }
        }
        unset($item);

        return $value;
    }

    /** Trusted generation adapters retain their own identity and can never bypass enrichment. */
    public function stageGenerated(User $actor, string $providerId, array $rows, string $submissionKey, array $context = []): CatalogueImportBatch
    {
        $provider = $this->registry->get($providerId);
        abort_unless($provider instanceof GenerationCatalogueProvider || $providerId === 'external_ai', 422);
        abort_unless($provider->requiresEnrichment(), 422);
        Validator::make(['questions' => $rows, 'submission_key' => $submissionKey], [
            'questions' => ['required', 'array', 'list', 'min:1', 'max:1000'], 'questions.*' => ['required', 'array'],
            'submission_key' => ['required', 'uuid'],
        ])->validate();
        $context = array_intersect_key($context, array_flip(['generation_id', 'model', 'provider_response_id', 'usage']));
        $hash = CatalogueGenerations::requestHash([$providerId, $rows, $context]);

        return DB::transaction(function () use ($actor, $provider, $rows, $submissionKey, $context, $hash): CatalogueImportBatch {
            $actor = $this->freshActor($actor, true, true);
            $setting = $this->settings->enabled($provider, true);
            if ($existing = $this->replay($actor, $submissionKey, $hash)) {
                return $existing;
            }
            if (count($rows) > $setting->config['max_batch_size']) {
                throw ValidationException::withMessages(['questions' => 'The generated question count exceeds this provider’s batch limit.']);
            }
            $batch = $this->newBatch($actor, $provider, $submissionKey, $hash, count($rows));
            $batch->status = 'running';
            $batch->started_at = now();
            $batch->save();
            $this->stageRows($actor, $provider, $batch, $rows, $context);
            $batch->status = 'complete';
            $batch->completed_at = now();
            $batch->save();
            AuditLog::record('catalogue.generation.staged', $actor);

            return $batch;
        }, 3);
    }

    public function startRemote(User $actor, string $providerId, array $input): CatalogueImportBatch
    {
        $this->freshActor($actor, false, true);
        $provider = $this->registry->get($providerId);
        if (! $provider instanceof RemoteCatalogueProvider) {
            throw ValidationException::withMessages(['provider_id' => 'Choose a supported remote question provider.']);
        }
        $submission = $this->submission($input);
        $data = Validator::make($input, ['amount' => ['required', 'integer', 'min:1', 'max:1000']])->validate();
        $query = $provider->validateParameters(array_replace($input, ['amount' => min($provider->maxPageSize(), (int) $data['amount'])]));
        $query['amount'] = (int) $data['amount'];
        $query = array_filter($query, fn ($value) => $value !== null);
        ksort($query);
        $hash = $this->requestHash([$providerId, $query]);

        return DB::transaction(function () use ($actor, $provider, $submission, $hash, $query): CatalogueImportBatch {
            $actor = $this->freshActor($actor, true, true);
            $setting = $this->settings->enabled($provider, true);
            if ($existing = $this->replay($actor, $submission, $hash)) {
                return $existing;
            }
            if ($query['amount'] > $setting->config['max_batch_size']) {
                throw ValidationException::withMessages(['amount' => 'The requested count exceeds this provider’s batch limit.']);
            }
            $batch = $this->newBatch($actor, $provider, $submission, $hash, $query['amount']);
            $batch->query = $query;
            $batch->save();
            ProcessCatalogueImport::dispatch($batch->id)->afterCommit();
            AuditLog::record('catalogue.import.queued', $actor);

            return $batch;
        }, 3);
    }

    public function resume(User $actor, CatalogueImportBatch $batch): CatalogueImportBatch
    {
        return DB::transaction(function () use ($actor, $batch): CatalogueImportBatch {
            $actor = $this->freshActor($actor, true, true);
            $batch = $this->ownedBatch($actor, $batch->id, true);
            $provider = $this->registry->get($batch->provider_id);
            $this->settings->enabled($provider, true);
            if (in_array($batch->status, ['queued', 'running', 'waiting'], true)) {
                return $batch;
            }
            if (! $provider instanceof RemoteCatalogueProvider || ! in_array($batch->status, ['paused', 'failed'], true)) {
                throw ValidationException::withMessages(['batch' => 'Only paused remote imports can be resumed.']);
            }
            $batch->status = 'queued';
            $batch->error_code = null;
            $batch->error_message = null;
            $batch->consecutive_failures = 0;
            $batch->next_attempt_at = null;
            $batch->save();
            ProcessCatalogueImport::dispatch($batch->id)->afterCommit();
            AuditLog::record('catalogue.import.resumed', $actor);

            return $batch;
        }, 3);
    }

    public function promote(User $actor, CatalogueImportItem $item): CatalogueVersion
    {
        return DB::transaction(function () use ($actor, $item): CatalogueVersion {
            $actor = $this->freshActor($actor, true, true);
            $batch = $this->ownedBatch($actor, $item->batch_id, true);
            $item = $batch->items()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($item->id);
            if ($item->status === 'imported') {
                if ($item->catalogue_version_id === null) {
                    throw ValidationException::withMessages(['item' => 'The previously imported catalogue revision no longer exists.']);
                }

                return CatalogueVersion::query()->whereHas('item', fn ($items) => $items->where('owner_id', $actor->id))
                    ->findOrFail($item->catalogue_version_id);
            }
            $provider = $this->registry->get($batch->provider_id);
            $this->settings->enabled($provider, true);
            if ($batch->requires_enrichment || $item->requires_enrichment || $provider->requiresEnrichment()) {
                throw ValidationException::withMessages(['item' => 'This source requires AI enrichment and review. That workflow is planned for M6.2.4–M6.2.5; the question must remain staged.']);
            }
            if ($batch->status !== 'complete' || $item->status !== 'pending_review' || $item->duplicate_of_id !== null || $item->validation_errors !== []) {
                throw ValidationException::withMessages(['item' => 'Only a valid question awaiting review in a completed import can be saved.']);
            }
            // The immutable promotion key gives the existing catalogue command its
            // own replay protection in addition to the locked staging row.
            $version = $this->catalogue->save($actor, null, [
                ...$item->candidate, 'submission_key' => $item->promotion_key,
            ]);
            $version->import_provenance = $item->provenance;
            $version->save();
            $item->status = 'imported';
            $item->catalogue_version_id = $version->id;
            $item->imported_at = now();
            $item->save();
            $batch->imported_count++;
            $batch->save();
            AuditLog::record('catalogue.import.promoted', $actor);

            return $version;
        }, 3);
    }

    public function reject(User $actor, CatalogueImportItem $item): CatalogueImportItem
    {
        return DB::transaction(function () use ($actor, $item): CatalogueImportItem {
            $actor = $this->freshActor($actor, true);
            $batch = $this->ownedBatch($actor, $item->batch_id, true);
            $item = $batch->items()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($item->id);
            if ($item->status === 'rejected') {
                return $item;
            }
            if ($item->status === 'imported') {
                throw ValidationException::withMessages(['item' => 'This row was already saved. Manage its revision from the catalogue.']);
            }
            $item->status = 'rejected';
            // Reconsidering a rejected source must be possible in a later batch.
            // Historical duplicate links and the source payload remain intact.
            $item->canonical_key = null;
            $item->save();
            $batch->rejected_count++;
            $batch->save();
            AuditLog::record('catalogue.import.rejected', $actor);

            return $item;
        }, 3);
    }

    /** Process at most one network page. A return value is the queue release delay. */
    public function processBatch(string $batchId): ?int
    {
        // The lease outlives the bounded HTTP timeout and the worker timeout. A
        // second queued copy cannot fetch the next page before state is committed.
        $lock = Cache::lock('catalogue-import:'.$batchId, 120);
        if (! $lock->get()) {
            return 6;
        }
        try {
            $batch = CatalogueImportBatch::query()->find($batchId);
            if ($batch === null || ! in_array($batch->status, ['queued', 'running', 'waiting'], true)) {
                return null;
            }
            if ($batch->next_attempt_at?->isFuture()) {
                return max(1, (int) ceil(now()->diffInSeconds($batch->next_attempt_at)));
            }
            try {
                $batch = DB::transaction(function () use ($batch): CatalogueImportBatch {
                    $actor = $this->freshActor(User::query()->findOrFail($batch->user_id), true, true);
                    $batch = $this->ownedBatch($actor, $batch->id, true);
                    $this->settings->enabled($this->registry->get($batch->provider_id), true);
                    $batch->status = 'running';
                    $batch->started_at ??= now();
                    $batch->save();

                    return $batch;
                }, 3);
                $provider = $this->registry->get($batch->provider_id);
                if (! $provider instanceof RemoteCatalogueProvider) {
                    $this->pause($batchId, 'unsupported_provider', 'This provider cannot continue a remote import.');

                    return null;
                }
                $page = $batch->pending_page;
                if ($page === null) {
                    $remaining = $batch->requested_count - $batch->processed_count;
                    if ($remaining <= 0) {
                        $this->complete($batchId);

                        return null;
                    }
                    $response = $provider->fetchPage(array_replace($batch->query, ['amount' => min($provider->maxPageSize(), $remaining)]), $batch->provider_state ?? []);
                    $page = [
                        'rows' => $response->rows, 'state' => $response->state,
                        'delay' => $response->delaySeconds, 'exhausted' => $response->exhausted,
                        'error_code' => $response->errorCode, 'error_message' => $response->errorMessage,
                    ];
                    // Keep a retrieved page durably before normalization. If a
                    // worker stops during staging, resume replays this response.
                    DB::transaction(function () use ($batch, $page): void {
                        $stored = CatalogueImportBatch::query()->where('user_id', $batch->user_id)
                            ->lockForUpdate()->find($batch->id);
                        if ($stored !== null) {
                            // The request was authorized before it began. Preserve
                            // its response even if access changed in flight: the
                            // provider token has already consumed these rows. Fresh
                            // authorization below still prevents staging/review.
                            $stored->pending_page = $page;
                            $stored->save();
                        }
                    }, 3);
                }

                return DB::transaction(function () use ($batch, $provider, $page): ?int {
                    $actor = $this->freshActor(User::query()->findOrFail($batch->user_id), true, true);
                    $batch = $this->ownedBatch($actor, $batch->id, true);
                    $this->settings->enabled($provider, true);
                    $progressed = $page['rows'] !== [] || $page['state'] !== ($batch->provider_state ?? []) || $page['exhausted'];
                    $batch->provider_state = $page['state'];
                    $batch->pending_page = null;
                    if ($page['error_code'] !== null || $progressed) {
                        $batch->error_code = $page['error_code'];
                        $batch->error_message = $page['error_message'];
                    }
                    if ($page['error_code'] !== null) {
                        $batch->consecutive_failures++;
                    } elseif ($progressed) {
                        // A shared limiter may defer this batch without making an
                        // HTTP request. That wait does not erase earlier failures.
                        $batch->consecutive_failures = 0;
                    }
                    if ($page['error_code'] !== null && ! $page['exhausted']
                        && ($page['delay'] === null || $batch->consecutive_failures >= 5)) {
                        $batch->status = 'paused';
                        $batch->next_attempt_at = null;
                        $batch->save();

                        return null;
                    }
                    $this->stageRows($actor, $provider, $batch, $page['rows']);
                    if ($page['exhausted'] || $batch->processed_count >= $batch->requested_count) {
                        $batch->status = 'complete';
                        $batch->completed_at = now();
                        $batch->next_attempt_at = null;
                        $batch->save();

                        return null;
                    }
                    $delay = max(1, (int) ($page['delay'] ?? 6));
                    $batch->status = 'waiting';
                    $batch->next_attempt_at = now()->addSeconds($delay);
                    $batch->save();

                    return $delay;
                }, 3);
            } catch (Throwable) {
                // Adapter/network exception messages may contain bodies or tokens.
                // Keep source data in staging and expose only a fixed safe message.
                $this->pause($batchId, 'processing_stopped', 'Import paused. Check your author access and provider settings, then resume. If it keeps failing, ask a system owner to inspect the provider configuration.');

                return null;
            }
        } finally {
            $lock->release();
        }
    }

    public function pause(string $batchId, string $code = 'worker_stopped', string $message = 'The worker stopped before completing this import. Resume it to continue from the last saved page.'): void
    {
        CatalogueImportBatch::query()->whereKey($batchId)->whereIn('status', ['queued', 'running', 'waiting'])
            ->update(['status' => 'paused', 'error_code' => $code, 'error_message' => $message, 'next_attempt_at' => null]);
    }

    private function complete(string $batchId): void
    {
        CatalogueImportBatch::query()->whereKey($batchId)->update([
            'status' => 'complete', 'completed_at' => now(), 'next_attempt_at' => null,
        ]);
    }

    private function stageRows(User $actor, CatalogueProvider $provider, CatalogueImportBatch $batch, array $rows, array $context = []): void
    {
        if (count($rows) > $batch->requested_count - $batch->processed_count) {
            throw ValidationException::withMessages(['batch' => 'The source returned more rows than this import requested.']);
        }
        foreach ($rows as $raw) {
            $position = $batch->processed_count + 1;
            $sourceHash = $provider->sourceFingerprint($raw);
            $canonicalKey = hash('sha256', serialize([$actor->id, $provider->id(), $sourceHash]));
            $candidate = null;
            $errors = [];
            try {
                $candidate = $provider->normalize($raw);
                $candidate['country'] ??= null;
                $content = QuestionContent::validate($candidate);
                if ($content['answer_type'] === 'multiple_choice') {
                    $prepared = [];
                    foreach ($content['options'] as $index => $label) {
                        if (trim($label ?? '') !== '') {
                            $prepared[$index] = ['label' => trim($label), 'image' => null, 'upload' => null];
                        }
                    }
                    QuestionContent::validateOptions($prepared, (int) $content['correct_option']);
                }
                $candidate = [...$content, ...CatalogueMetadata::validate($actor, $candidate)];
            } catch (ValidationException $error) {
                $errors = $error->errors();
            }
            // Invalid metadata must not reserve a content fingerprint forever:
            // a corrected source row can later become the canonical candidate.
            $canonical = $errors === [] ? CatalogueImportItem::query()->where('user_id', $actor->id)
                ->where('canonical_key', $canonicalKey)->lockForUpdate()->first() : null;
            $item = new CatalogueImportItem;
            $item->batch_id = $batch->id;
            $item->user_id = $actor->id;
            $item->position = $position;
            $item->source_hash = $sourceHash;
            $item->canonical_key = $errors === [] && $canonical === null ? $canonicalKey : null;
            $item->duplicate_of_id = $canonical?->id;
            $item->raw_payload = $raw;
            $item->candidate = $candidate;
            $item->text_fingerprint = $errors === [] ? CatalogueTextIdentity::question($candidate) : null;
            $item->validation_errors = $errors;
            $item->requires_enrichment = $batch->requires_enrichment;
            $item->promotion_key = (string) Str::uuid7();
            $item->provenance = [
                ...$provider->provenance($raw),
                ...$context,
                'provider_id' => $provider->id(), 'provider_version' => $batch->provider_version,
                'source_hash' => $sourceHash, 'batch_id' => $batch->id, 'row' => $position,
                'source_filename' => $batch->source_filename, 'source_checksum' => $batch->source_checksum,
                'retrieved_at' => now()->toIso8601String(),
            ];
            $item->status = match (true) {
                $canonical !== null => 'duplicate',
                $errors !== [] => 'invalid',
                $batch->requires_enrichment => 'pending_ai',
                default => 'pending_review',
            };
            $item->save();
            $batch->processed_count++;
            if ($item->status === 'duplicate') {
                $batch->duplicate_count++;
            } elseif ($item->status === 'invalid') {
                $batch->invalid_count++;
            } else {
                $batch->valid_count++;
            }
        }
        $batch->save();
    }

    private function newBatch(User $actor, CatalogueProvider $provider, string $submission, string $hash, int $count): CatalogueImportBatch
    {
        $batch = new CatalogueImportBatch;
        $batch->user_id = $actor->id;
        $batch->provider_id = $provider->id();
        $batch->provider_version = $provider->version();
        $batch->requires_enrichment = $provider->requiresEnrichment();
        $batch->status = 'queued';
        $batch->submission_key = $submission;
        $batch->request_hash = $hash;
        $batch->requested_count = $count;
        $batch->processed_count = 0;
        $batch->valid_count = 0;
        $batch->invalid_count = 0;
        $batch->duplicate_count = 0;
        $batch->imported_count = 0;
        $batch->rejected_count = 0;

        return $batch;
    }

    private function freshActor(User $actor, bool $lock = false, bool $excludePlayers = false): User
    {
        $query = User::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $actor = $query->findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);
        abort_if($excludePlayers && QuestionCatalogue::playing($actor), 403, 'Question imports and source previews are unavailable while you are competing in a live event.');

        return $actor;
    }

    private function ownedBatch(User $actor, string $id, bool $lock = false): CatalogueImportBatch
    {
        $query = CatalogueImportBatch::query()->where('user_id', $actor->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    private function replay(User $actor, string $submission, string $hash): ?CatalogueImportBatch
    {
        $existing = CatalogueImportBatch::query()->where('user_id', $actor->id)->where('submission_key', $submission)->first();
        if ($existing !== null) {
            abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This form was already used for different source content. Start a new import.');
        }

        return $existing;
    }

    private function submission(array $input): string
    {
        $data = Validator::make($input, ['submission_key' => ['required', 'uuid']])->validate();

        return strtolower($data['submission_key']);
    }

    private function requestHash(array $value): string
    {
        return hash('sha256', serialize($value));
    }
}
