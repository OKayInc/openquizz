<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\GenerationCatalogueProvider;
use App\Models\CatalogueAiSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class CatalogueAiSettings
{
    public const DEFAULTS = ['max_output_tokens' => 8000, 'daily_request_limit' => 20,
        'author_daily_request_limit' => 5, 'max_active_requests' => 2];

    public function __construct(private CatalogueProviderRegistry $registry, private CatalogueProviderSettings $providers) {}

    public function descriptors(User $actor): array
    {
        $providers = $this->providers->descriptors($actor);
        $settings = CatalogueAiSetting::query()->get()->keyBy('provider_id');
        $result = [];
        foreach ($this->registry->all() as $id => $provider) {
            if (! $provider instanceof GenerationCatalogueProvider) {
                continue;
            }
            $setting = $settings->get($id);
            $result[$id] = [
                'id' => $id, 'name' => $provider->name(), 'generation' => true,
                'enabled' => $providers[$id]['enabled'],
                'configured' => $setting?->getRawOriginal('api_key') !== null && $setting?->model !== null,
                'model' => $setting?->model, 'max_batch_size' => $providers[$id]['config']['max_batch_size'],
            ];
            foreach (self::DEFAULTS as $field => $value) {
                $result[$id][$field] = $setting?->{$field} ?? $value;
            }
        }

        return $result;
    }

    public function update(User $actor, string $providerId, #[SensitiveParameter] array $input): CatalogueAiSetting
    {
        $provider = $this->registry->get($providerId);
        abort_unless($provider instanceof GenerationCatalogueProvider, 404);
        $data = Validator::make($input + self::DEFAULTS + ['max_batch_size' => 5, 'clear_key' => false], [
            'enabled' => ['required', 'boolean'],
            'model' => ['nullable', 'required_if:enabled,1,true', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]*\z/'],
            'api_key' => ['nullable', 'string', 'min:20', 'max:512', 'regex:/\A[\x21-\x7e]+\z/'],
            'clear_key' => ['required', 'boolean'],
            'max_batch_size' => ['required', 'integer', 'min:1', 'max:10'],
            'max_output_tokens' => ['required', 'integer', 'min:512', 'max:16000'],
            'daily_request_limit' => ['required', 'integer', 'min:1', 'max:500'],
            'author_daily_request_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'max_active_requests' => ['required', 'integer', 'min:1', 'max:5'],
        ])->validate();
        if ($data['clear_key'] && ! empty($data['api_key'])) {
            throw ValidationException::withMessages(['api_key' => 'Either replace the credential or clear it.']);
        }

        return DB::transaction(function () use ($actor, $provider, $data): CatalogueAiSetting {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail() && $actor->is_system_owner, 403);
            $this->providers->update($actor, $provider->id(), ['enabled' => $data['enabled'], 'max_batch_size' => $data['max_batch_size']]);
            $setting = CatalogueAiSetting::query()->firstOrCreate(['provider_id' => $provider->id()]);
            $setting = CatalogueAiSetting::query()->lockForUpdate()->findOrFail($setting->id);
            if ($data['clear_key']) {
                $setting->api_key = null;
            } elseif (! empty($data['api_key'])) {
                $setting->api_key = $data['api_key'];
            }
            if ($data['enabled'] && ($setting->getAttributes()['api_key'] ?? null) === null) {
                throw ValidationException::withMessages(['api_key' => 'Add a provider API credential before enabling generation.']);
            }
            $setting->model = $data['model'] ?? null;
            foreach (array_keys(self::DEFAULTS) as $field) {
                $setting->{$field} = (int) $data[$field];
            }
            $setting->updated_by = $actor->id;
            $setting->save();
            AuditLog::record('catalogue.ai_provider.updated', $actor);

            return $setting;
        }, 3);
    }

    /** Call inside a transaction when reserving or starting billable work. */
    public function ready(string $providerId, bool $lock = false): array
    {
        $provider = $this->registry->get($providerId);
        if (! $provider instanceof GenerationCatalogueProvider) {
            throw ValidationException::withMessages(['provider_id' => 'Choose a configured generation provider.']);
        }
        $configuration = $this->providers->enabled($provider, $lock);
        $query = CatalogueAiSetting::query()->where('provider_id', $providerId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $setting = $query->first();
        if ($setting === null || $setting->getRawOriginal('api_key') === null || $setting->model === null) {
            throw ValidationException::withMessages(['provider_id' => 'The generation provider needs a model and API credential. Ask a system owner to configure it.']);
        }

        return [$provider, $configuration, $setting];
    }
}
