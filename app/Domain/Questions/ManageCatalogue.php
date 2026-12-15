<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Standalone authoring always creates a private revision with independent media. */
final class ManageCatalogue
{
    public static function authorizeEdit(User $actor, CatalogueVersion $version): void
    {
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);
        abort_unless($version->item->owner_id === $actor->id, 404);
        abort_unless($version->revision === (int) $version->item->versions()->max('revision'), 409,
            'This question has a newer revision. Open the latest version before editing.');
        abort_if($version->status === 'pending', 409, 'Withdraw the pending submission before editing.');
    }

    public static function fingerprint(CatalogueVersion $version): string
    {
        $media = $version->media()->orderBy('kind')->orderBy('id')->get()->map->getAttributes()->all();
        $attributes = $version->only([
            ...CatalogueMetadata::FIELDS, 'audience', 'id', 'catalogue_item_id', 'revision', 'status',
            'prompt', 'answer_type', 'snapshot', 'reviewed_by', 'reviewed_at', 'created_at', 'updated_at',
        ]);

        return hash_hmac('sha256', serialize(self::canonical([$attributes, $media])), config('app.key'));
    }

    public function save(User $actor, ?CatalogueVersion $previous, array $input): CatalogueVersion
    {
        $written = [];
        try {
            return DB::transaction(function () use ($actor, $previous, $input, &$written): CatalogueVersion {
                $actor = $this->lockActor($actor);
                $item = null;
                if ($previous !== null) {
                    $item = CatalogueItem::query()->where('owner_id', $actor->id)
                        ->lockForUpdate()->findOrFail($previous->catalogue_item_id);
                    $previous = $item->versions()->with('media')->lockForUpdate()->findOrFail($previous->id);
                }
                $data = QuestionContent::validate($input, [
                    'submission_key' => ['required', 'uuid'],
                    'fingerprint' => [$previous === null ? 'nullable' : 'required', 'string', 'size:64'],
                    'prompt_image_ids' => ['nullable', 'array', 'list', 'max:8'],
                    'prompt_image_ids.*' => ['required', 'uuid', 'distinct'],
                    'option_media_ids' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'array:0,1,2,3,4,5,6,7'],
                    'option_media_ids.*' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'uuid', 'distinct'],
                ]);
                $metadata = CatalogueMetadata::validate($actor, $input, $previous);
                $key = $this->submissionKey($actor, 'save', $data['submission_key']);
                $hash = self::requestHash(['save', $previous?->id, $data, $metadata]);
                if ($existing = $this->replay($actor, $key, $hash)) {
                    return $existing;
                }
                if ($previous !== null) {
                    self::authorizeEdit($actor, $previous);
                    if (! hash_equals(self::fingerprint($previous), $data['fingerprint'])) {
                        throw ValidationException::withMessages(['fingerprint' => 'This question changed. Reload the editor before saving.']);
                    }
                }

                $media = $previous?->media ?? collect();
                $prompts = $this->preparePromptImages($data, $input, $media);
                $options = $data['answer_type'] === 'multiple_choice'
                    ? $this->prepareOptions($data, $input, $media) : [];
                $item ??= $this->createItem($actor, $key);
                $version = $item->versions()->make();
                foreach ($metadata as $field => $value) {
                    $version->{$field} = $value;
                }
                $version->revision = $previous === null ? 1 : $previous->revision + 1;
                $version->status = 'private';
                $version->import_provenance = $previous?->import_provenance;
                $version->prompt = $data['prompt'];
                $version->answer_type = $data['answer_type'];
                $version->submission_key = $key;
                $version->request_hash = $hash;
                $version->snapshot = [
                    'exact_answer' => $data['answer_type'] === 'multiple_choice' ? null : $data['exact_answer'],
                    'alternative_answers' => $data['alternative_answers'] ?? null,
                    'answer_mode' => $data['answer_mode'] ?? null,
                    'buzzer_delivery' => $data['buzzer_delivery'] ?? 'verbal',
                    'time_limit_seconds' => isset($data['time_limit_seconds']) ? (int) $data['time_limit_seconds'] : null,
                    'is_tiebreaker' => (bool) ($data['is_tiebreaker'] ?? false),
                    'options' => array_values(array_map(fn ($index, $option) => [
                        'label' => $option['label'], 'is_correct' => $index === (int) $data['correct_option'],
                        'position' => array_search($index, array_keys($options), true) + 1,
                    ], array_keys($options), $options)),
                ];
                $version->text_fingerprint = CatalogueTextIdentity::version($version);
                $version->save();

                foreach ($prompts as $index => $image) {
                    $version->media()->create([
                        'kind' => 'prompt', 'position' => $index + 1,
                        ...CatalogueSnapshot::copyImage($image, $written),
                    ]);
                }
                $position = count($prompts);
                foreach ($data['question_images'] ?? [] as $upload) {
                    $version->media()->create([
                        'kind' => 'prompt', 'position' => ++$position,
                        ...QuestionMedia::store($upload, $written),
                    ]);
                }
                foreach (array_values($options) as $index => $option) {
                    $image = $option['upload'] instanceof UploadedFile
                        ? QuestionMedia::store($option['upload'], $written)
                        : ($option['stored'] ? CatalogueSnapshot::copyImage($option['stored'], $written) : null);
                    if ($image !== null) {
                        $version->media()->create(['kind' => 'option', 'position' => $index + 1, ...$image]);
                    }
                }
                AuditLog::record('catalogue.authored', $actor);

                return $version;
            });
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        }
    }

    public function duplicate(User $actor, CatalogueVersion $source, string $submissionKey): CatalogueVersion
    {
        Validator::make(['submission_key' => $submissionKey], ['submission_key' => ['required', 'uuid']])->validate();
        $written = [];
        try {
            return DB::transaction(function () use ($actor, $source, $submissionKey, &$written): CatalogueVersion {
                $actor = $this->lockActor($actor);
                $item = CatalogueItem::query()->lockForUpdate()->findOrFail($source->catalogue_item_id);
                $source = $item->versions()->with('media')->lockForUpdate()->findOrFail($source->id);

                return $this->copy($actor, $source, $this->submissionKey($actor, 'duplicate', $submissionKey), $written);
            });
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        }
    }

    public function retire(User $actor, CatalogueVersion $version): void
    {
        DB::transaction(function () use ($actor, $version): void {
            $actor = $this->lockActor($actor);
            $item = CatalogueItem::query()->where('owner_id', $actor->id)
                ->lockForUpdate()->findOrFail($version->catalogue_item_id);
            $version = $item->versions()->lockForUpdate()->findOrFail($version->id);
            $this->requireLatest($version);
            $this->retireItem($actor, $item);
        });
    }

    public function bulk(User $actor, array $versionIds, string $action, string $submissionKey): int
    {
        Validator::make(['version_ids' => $versionIds, 'action' => $action, 'submission_key' => $submissionKey], [
            'version_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'version_ids.*' => ['required', 'uuid', 'distinct'],
            'action' => ['required', 'in:submit,retire,duplicate'],
            'submission_key' => ['required', 'uuid'],
        ])->validate();
        $written = [];
        try {
            return DB::transaction(function () use ($actor, $versionIds, $action, $submissionKey, &$written): int {
                $actor = $this->lockActor($actor);
                $ids = CatalogueVersion::query()->whereIn('id', $versionIds)->pluck('catalogue_item_id');
                $items = CatalogueItem::query()->where('owner_id', $actor->id)->whereIn('id', $ids)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $versions = CatalogueVersion::query()->whereIn('id', $versionIds)
                    ->whereIn('catalogue_item_id', $items->keys())->orderBy('id')->lockForUpdate()->get();
                abort_unless($versions->count() === count($versionIds), 404);
                foreach ($versions as $version) {
                    $version->setRelation('item', $items->get($version->catalogue_item_id));
                    $this->requireLatest($version);
                }
                foreach ($versions as $version) {
                    if ($action === 'retire') {
                        $this->retireItem($actor, $version->item);
                    } elseif ($action === 'submit') {
                        // A repeated click while the batch is awaiting review is harmless.
                        if ($version->status !== 'pending') {
                            (new QuestionCatalogue)->moderate($actor, $version, 'submit');
                        }
                    } else {
                        $key = $this->submissionKey($actor, 'bulk_duplicate', $submissionKey.'|'.$version->id);
                        $this->copy($actor, $version, $key, $written);
                    }
                }

                return $versions->count();
            });
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        }
    }

    private function lockActor(User $actor): User
    {
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);

        return $actor;
    }

    private function createItem(User $actor, string $key): CatalogueItem
    {
        $item = new CatalogueItem;
        $item->owner_id = $actor->id;
        $item->creation_key = $key;
        $item->save();

        return $item;
    }

    private function requireLatest(CatalogueVersion $version): void
    {
        abort_unless($version->revision === (int) $version->item->versions()->max('revision'), 409,
            'A selected question has a newer revision. Reload the catalogue before continuing.');
    }

    private function retireItem(User $actor, CatalogueItem $item): void
    {
        if ($item->versions()->where('status', '!=', 'retired')->update(['status' => 'retired', 'updated_at' => now()])) {
            AuditLog::record('catalogue.retired', $actor);
        }
    }

    private function copy(User $actor, CatalogueVersion $source, string $key, array &$written): CatalogueVersion
    {
        QuestionCatalogue::authorizeView($actor, $source);
        abort_if(QuestionCatalogue::locked($actor, $source), 403);
        abort_unless($source->item->owner_id === $actor->id
            || ($source->status === 'published' && $source->access === 'free'), 403);
        $hash = self::requestHash(['duplicate', $source->id]);
        if ($existing = $this->replay($actor, $key, $hash)) {
            return $existing;
        }
        $item = $this->createItem($actor, $key);
        $version = $item->versions()->make();
        foreach (CatalogueMetadata::FIELDS as $field) {
            $version->{$field} = $field === 'audience_tags'
                ? QuestionClassification::audienceTags($source) : $source->getRawOriginal($field);
        }
        $version->revision = 1;
        $version->status = 'private';
        $version->prompt = $source->prompt;
        $version->answer_type = $source->answer_type;
        $version->snapshot = $source->snapshot;
        $version->text_fingerprint = CatalogueTextIdentity::version($version);
        $version->import_provenance = $source->import_provenance;
        $version->submission_key = $key;
        $version->request_hash = $hash;
        $version->save();
        foreach ($source->media as $image) {
            $version->media()->create([
                'kind' => $image->kind, 'position' => $image->position,
                ...CatalogueSnapshot::copyImage($image, $written),
            ]);
        }
        AuditLog::record('catalogue.duplicated', $actor);

        return $version;
    }

    private function preparePromptImages(array $data, array $input, Collection $media): array
    {
        $prompts = $media->where('kind', 'prompt')->keyBy('id');
        if ($prompts->isNotEmpty() && ! array_key_exists('prompt_image_ids', $input)) {
            throw ValidationException::withMessages(['prompt_image_ids' => 'Reload the editor to preserve existing question images.']);
        }
        $ids = $data['prompt_image_ids'] ?? [];
        if (count($ids) + count($data['question_images'] ?? []) > QuestionMedia::MAX_PROMPT_IMAGES) {
            throw ValidationException::withMessages(['question_images' => 'A question can have at most eight images.']);
        }
        $retained = [];
        foreach ($ids as $id) {
            $image = $prompts->get($id);
            if ($image === null) {
                throw ValidationException::withMessages(['prompt_image_ids' => 'A question image is no longer valid. Reload the editor.']);
            }
            $retained[] = $image;
        }

        return $retained;
    }

    private function prepareOptions(array $data, array $input, Collection $media): array
    {
        $images = $media->where('kind', 'option')->keyBy('id');
        if ($images->isNotEmpty() && ! array_key_exists('option_media_ids', $input)) {
            throw ValidationException::withMessages(['option_media_ids' => 'Reload the editor to preserve existing answer images.']);
        }
        $ids = $data['option_media_ids'] ?? [];
        $uploads = $data['option_images'] ?? [];
        $removals = $data['remove_option_images'] ?? [];
        foreach ([$ids, $uploads, $removals] as $fields) {
            if (array_diff_key($fields, $data['options']) !== []) {
                throw ValidationException::withMessages(['options' => 'Image fields must refer to an answer option.']);
            }
        }
        $prepared = [];
        foreach ($data['options'] as $index => $label) {
            $label = trim($label ?? '');
            $id = $ids[$index] ?? null;
            $existing = $id === null ? null : $images->get($id);
            if ($id !== null && $existing === null) {
                throw ValidationException::withMessages(['option_media_ids' => 'An answer image is no longer valid. Reload the editor.']);
            }
            $upload = $uploads[$index] ?? null;
            $retained = $existing && ! ($removals[$index] ?? false) && $upload === null ? $existing : null;
            if ($label === '' && $retained === null && $upload === null) {
                continue;
            }
            $prepared[$index] = [
                'label' => $label === '' ? null : $label,
                'image' => $retained?->only(['path', 'mime', 'size_bytes', 'sha256']),
                'stored' => $retained,
                'upload' => $upload,
            ];
        }
        QuestionContent::validateOptions($prepared, (int) $data['correct_option']);

        return $prepared;
    }

    private function submissionKey(User $actor, string $operation, string $key): string
    {
        return hash('sha256', serialize([$actor->id, $operation, $key]));
    }

    private function replay(User $actor, string $key, string $hash): ?CatalogueVersion
    {
        $existing = CatalogueVersion::query()->where('submission_key', $key)->first();
        if ($existing !== null) {
            abort_unless($existing->item->owner_id === $actor->id && hash_equals((string) $existing->request_hash, $hash), 409,
                'This form was already used with different content. Open a new form before saving.');
        }

        return $existing;
    }

    private static function requestHash(array $value): string
    {
        return hash('sha256', serialize(self::canonical($value)));
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return ['sha256' => QuestionMedia::digest($value), 'mime' => $value->getMimeType(), 'bytes' => $value->getSize()];
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
