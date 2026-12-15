<?php

namespace App\Domain\Questions;

use App\Domain\Events\EventReadiness;
use App\Domain\Events\EventState;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Identity\AuditLog;
use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

final class QuestionCatalogue
{
    public static function canBrowse(User $user): bool
    {
        return $user->hasVerifiedEmail() && ($user->is_system_owner || $user->can_create_events || $user->hostedEvents()->exists());
    }

    public static function playing(User $user): bool
    {
        return EventRegistration::query()->where('user_id', $user->id)
            ->whereHas('event', fn ($events) => $events->whereIn('state', [EventState::Live, EventState::Paused]))->exists();
    }

    public static function latestOwned(User $user): Builder
    {
        return CatalogueVersion::query()->whereHas('item', fn ($items) => $items->where('owner_id', $user->id))
            ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('catalogue_versions as newer')
                ->whereColumn('newer.catalogue_item_id', 'catalogue_versions.catalogue_item_id')
                ->whereColumn('newer.revision', '>', 'catalogue_versions.revision'));
    }

    /** A host sees their own history, published versions and (for system owners) the review queue. */
    public static function authorizeView(User $user, CatalogueVersion $version): void
    {
        abort_unless(self::canBrowse($user), 403);
        if ($user->id === $version->item->owner_id) {
            return;
        }

        abort_if(self::playing($user), 403);
        abort_unless($version->status === 'published' || ($user->is_system_owner && $version->status === 'pending'), 404);
    }

    public static function locked(User $user, CatalogueVersion $version): bool
    {
        return $version->access === 'paid' && $user->id !== $version->item->owner_id
            && ! ($user->is_system_owner && $version->status === 'pending');
    }

    public function save(User $actor, TriviaEvent $event, string $question, array $input): CatalogueVersion
    {
        $data = Validator::make($input, [
            'previous_id' => ['nullable', 'uuid'],
            'fingerprint' => ['required', 'string', 'size:64'],
            'category' => ['nullable', 'string', 'max:120'],
            'difficulty' => ['nullable', 'in:easy,medium,hard'],
            'tags' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:500'],
            'licence' => ['nullable', 'string', 'max:255'],
            'access' => ['required', 'in:free,paid'],
        ])->validate();

        $written = [];
        try {
            return DB::transaction(function () use ($actor, $event, $question, $data, $input, &$written): CatalogueVersion {
                $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
                $actor = $actor->fresh();
                PlayRules::authorizeHost($actor, $event);
                $source = $event->questions()->with(['category', 'images', 'options'])->findOrFail($question);
                $metadata = null;
                // Retrying the same save must not create another item and duplicate
                // its files, even when saving from a read-only event.
                if (! isset($data['previous_id'])) {
                    $metadata = CatalogueMetadata::validate($actor, $input, $source);
                    // Keep the pre-authoring key for existing event forms, so
                    // retrying a save across an upgrade preserves its identity.
                    $request = $data;
                    foreach (array_diff(CatalogueMetadata::FIELDS, ['category', 'difficulty', 'tags', 'source', 'licence', 'access']) as $field) {
                        if ($field === 'audience_tags' && ! array_key_exists($field, $input)) {
                            if (isset($input['audience']) && trim($input['audience']) !== '') {
                                $request['audience'] = trim($input['audience']);
                            }

                            continue;
                        }
                        if (array_key_exists($field, $input) && $metadata[$field] !== null) {
                            $request[$field] = $metadata[$field];
                        }
                    }
                    ksort($request);
                    $key = hash('sha256', serialize([$actor->id, $source->id, $request]));
                    $existing = CatalogueItem::where('owner_id', $actor->id)->where('creation_key', $key)->first();
                    if ($existing) {
                        return $existing->versions()->where('revision', 1)->firstOrFail();
                    }
                }
                if (! hash_equals(CatalogueSnapshot::fingerprint($source), $data['fingerprint'])) {
                    throw ValidationException::withMessages(['question' => 'This question changed. Reload it before saving.']);
                }
                $issues = (new EventReadiness)->questionIssues($event, $source, true);
                if ($issues !== []) {
                    throw ValidationException::withMessages(['question' => $issues]);
                }

                if (isset($data['previous_id'])) {
                    $previous = CatalogueVersion::query()->findOrFail($data['previous_id']);
                    $item = CatalogueItem::query()->where('owner_id', $actor->id)->lockForUpdate()->findOrFail($previous->catalogue_item_id);
                    $latest = $item->versions()->orderByDesc('revision')->lockForUpdate()->firstOrFail();
                    abort_if($latest->id !== $previous->id || $latest->status === 'pending', 409, 'Choose the latest version after review.');
                    $revision = $latest->revision + 1;
                    $preserved = [];
                    foreach (CatalogueMetadata::FIELDS as $field) {
                        $preserved[$field] = in_array($field, ['valid_from', 'valid_until', 'review_on'], true)
                            ? $previous->{$field}?->format('Y-m-d') : $previous->getRawOriginal($field);
                    }
                    // An explicit empty tag list marks an intentional local edit.
                    // Truly uninitialized old event questions keep the previous
                    // classification, or inherit it from their original version.
                    $classificationSource = QuestionClassification::hasStoredValues($source) || $source->catalogue_version_id
                        ? $source : $previous;
                    $preserved = array_replace($preserved, QuestionClassification::values($classificationSource));
                    if (array_key_exists('audience', $input) && ! array_key_exists('audience_tags', $input)) {
                        unset($preserved['audience_tags']);
                    }
                    $metadata = CatalogueMetadata::validate($actor, array_replace($preserved, $input), $classificationSource);
                } else {
                    $item = new CatalogueItem;
                    $item->owner_id = $actor->id;
                    $item->creation_key = $key;
                    $item->save();
                    $revision = 1;
                }

                $version = $item->versions()->make();
                $version->revision = $revision;
                foreach ($metadata as $field => $value) {
                    $version->{$field} = $value;
                }
                $version->status = 'private';
                $version->import_provenance = isset($data['previous_id'])
                    ? $previous->import_provenance
                    : ($source->catalogue_version_id === null ? null
                        : CatalogueVersion::query()->find($source->catalogue_version_id)?->import_provenance);
                CatalogueSnapshot::capture($source, $version, $written);
                if ($event->state === EventState::Draft && ($source->catalogue_version_id === null
                    || $item->versions()->whereKey($source->catalogue_version_id)->exists())) {
                    $source->catalogue_version_id = $version->id;
                    $source->save();
                }
                AuditLog::record('catalogue.saved', $actor, $event);

                return $version;
            });
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        }
    }

    public function import(User $actor, CatalogueVersion $version, string $eventId): TriviaQuestion
    {
        $written = [];
        try {
            return DB::transaction(function () use ($actor, $version, $eventId, &$written): TriviaQuestion {
                $event = TriviaEvent::query()->lockForUpdate()->findOrFail($eventId);
                $version = CatalogueVersion::query()->lockForUpdate()->findOrFail($version->id);
                $actor = $actor->fresh();
                Gate::forUser($actor)->authorize('manage', $event);
                self::authorizeView($actor, $version);
                abort_unless($event->state === EventState::Draft, 422);
                abort_if($version->status === 'retired', 409, 'Save a new revision before reusing a retired question.');
                abort_unless($version->access === 'free' && ($version->status === 'published' || $version->item->owner_id === $actor->id), 403);
                if ($event->questions()->where('catalogue_version_id', $version->id)->exists()) {
                    throw ValidationException::withMessages(['destination_event_id' => 'This version is already in the event. Use Duplicate in the question bank to repeat it.']);
                }

                $question = CatalogueSnapshot::append($version, $event, $written);
                AuditLog::record('catalogue.imported', $actor, $event);

                return $question;
            });
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        }
    }

    public function moderate(User $actor, CatalogueVersion $version, string $action): void
    {
        DB::transaction(function () use ($actor, $version, $action): void {
            $item = CatalogueItem::query()->lockForUpdate()->findOrFail($version->catalogue_item_id);
            $version = $item->versions()->lockForUpdate()->findOrFail($version->id);
            $actor = $actor->fresh();
            self::authorizeView($actor, $version);
            $mine = $actor->id === $item->owner_id;
            $admin = $actor->is_system_owner && ! self::playing($actor);
            switch ($action) {
                case 'submit':
                    abort_unless($mine, 403);
                    abort_unless($version->status === 'private' && $version->revision === (int) $item->versions()->max('revision'), 409);
                    if (! $version->source || ! $version->licence) {
                        throw ValidationException::withMessages(['licence' => 'Save a revision with a source and licence before submitting.']);
                    }
                    $version->status = 'pending';
                    break;
                case 'approve':
                case 'reject':
                    abort_unless($admin, 403);
                    abort_unless($version->status === 'pending', 409);
                    $version->reviewed_by = $actor->id;
                    $version->reviewed_at = now();
                    $version->status = $action === 'approve' ? 'published' : 'rejected';
                    if ($action === 'approve') {
                        $item->versions()->where('status', 'published')->update(['status' => 'retired']);
                    }
                    break;
                case 'withdraw':
                    abort_unless($mine || $admin, 403);
                    abort_unless(in_array($version->status, ['pending', 'published'], true), 409);
                    $version->status = 'retired';
                    break;
                default:
                    abort(422);
            }
            $version->save();
            AuditLog::record('catalogue.'.$action, $actor);
        }, 3);
    }
}
