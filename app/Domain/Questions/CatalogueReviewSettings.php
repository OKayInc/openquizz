<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\ReviewCatalogueProvider;
use App\Models\CatalogueReviewSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Review spending is enabled separately from draft generation and old review intents. */
final class CatalogueReviewSettings
{
    public const DEFAULTS = [
        'max_output_tokens' => 8000, 'daily_request_limit' => 20,
        'author_daily_request_limit' => 5, 'max_active_requests' => 2,
    ];

    public function __construct(private CatalogueProviderRegistry $registry) {}

    public function descriptors(User $actor): array
    {
        $settings = CatalogueReviewSetting::query()->get()->keyBy('provider_id');
        $result = [];
        foreach ($this->registry->all() as $id => $provider) {
            if (! $provider instanceof ReviewCatalogueProvider) {
                continue;
            }
            $setting = $settings->get($id);
            $result[$id] = [
                'id' => $id, 'name' => $provider->name(), 'enabled' => $setting?->enabled ?? false,
                'configured' => $setting?->getRawOriginal('api_key') !== null && $setting?->model !== null,
                'has_key' => $setting?->getRawOriginal('api_key') !== null,
                'model' => $setting?->model, 'image_model' => $setting?->image_model,
                'web_search_enabled' => $setting?->web_search_enabled ?? true,
            ];
            foreach (self::DEFAULTS as $field => $value) {
                $result[$id][$field] = $setting?->{$field} ?? $value;
            }
        }

        return $result;
    }

    public function update(User $actor, string $providerId, #[SensitiveParameter] array $input): CatalogueReviewSetting
    {
        $provider = $this->registry->get($providerId);
        abort_unless($provider instanceof ReviewCatalogueProvider, 404);
        $data = Validator::make($input + self::DEFAULTS + ['clear_key' => false, 'web_search_enabled' => true], [
            'enabled' => ['required', 'boolean'],
            'model' => ['nullable', 'required_if:enabled,1,true', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]*\z/'],
            'image_model' => ['nullable', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]*\z/'],
            'api_key' => ['nullable', 'string', 'min:20', 'max:512', 'regex:/\A[\x21-\x7e]+\z/'],
            'clear_key' => ['required', 'boolean'],
            'web_search_enabled' => ['required', 'boolean'],
            'max_output_tokens' => ['required', 'integer', 'min:512', 'max:16000'],
            'daily_request_limit' => ['required', 'integer', 'min:1', 'max:500'],
            'author_daily_request_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'max_active_requests' => ['required', 'integer', 'min:1', 'max:5'],
        ])->validate();
        if ($data['clear_key'] && ! empty($data['api_key'])) {
            throw ValidationException::withMessages(['api_key' => 'Either replace the credential or clear it.']);
        }

        return DB::transaction(function () use ($actor, $providerId, $data): CatalogueReviewSetting {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail() && $actor->is_system_owner, 403);
            $setting = CatalogueReviewSetting::query()->firstOrCreate(['provider_id' => $providerId]);
            $setting = CatalogueReviewSetting::query()->lockForUpdate()->findOrFail($setting->id);
            if ($data['clear_key']) {
                $setting->api_key = null;
            } elseif (! empty($data['api_key'])) {
                $setting->api_key = $data['api_key'];
            }
            if ($data['enabled'] && ($setting->getAttributes()['api_key'] ?? null) === null) {
                throw ValidationException::withMessages(['api_key' => 'Add a review provider API credential before enabling paid review.']);
            }
            $setting->enabled = (bool) $data['enabled'];
            $setting->model = $data['model'] ?? null;
            $setting->image_model = $data['image_model'] ?? null;
            $setting->web_search_enabled = (bool) $data['web_search_enabled'];
            foreach (array_keys(self::DEFAULTS) as $field) {
                $setting->{$field} = (int) $data[$field];
            }
            $setting->updated_by = $actor->id;
            $setting->save();
            AuditLog::record('catalogue.review_provider.updated', $actor);

            return $setting;
        }, 3);
    }

    /** Call under a transaction to serialize reservations and billable attempts. */
    public function ready(string $providerId, bool $lock = false, bool $graphic = false): array
    {
        $provider = $this->registry->get($providerId);
        if (! $provider instanceof ReviewCatalogueProvider) {
            throw ValidationException::withMessages(['provider_id' => 'Choose a registered AI review provider.']);
        }
        $query = CatalogueReviewSetting::query()->where('provider_id', $providerId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $setting = $query->first();
        if ($setting === null || ! $setting->enabled || $setting->getRawOriginal('api_key') === null || $setting->model === null) {
            throw ValidationException::withMessages(['provider_id' => 'Ask a system owner to configure and enable the AI review provider before starting paid work.']);
        }
        if ($graphic && $setting->image_model === null) {
            throw ValidationException::withMessages(['graphic' => 'A system owner must configure an image model before generating review graphics.']);
        }

        return [$provider, $setting];
    }
}
