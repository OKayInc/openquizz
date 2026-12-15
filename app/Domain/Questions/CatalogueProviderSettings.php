<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Questions\Providers\CatalogueProvider;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\FileCatalogueProvider;
use App\Domain\Questions\Providers\GenerationCatalogueProvider;
use App\Models\CatalogueProviderSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Only trusted registered adapters may have deployment settings. */
final class CatalogueProviderSettings
{
    public function __construct(private CatalogueProviderRegistry $registry) {}

    public function descriptors(User $actor): array
    {
        $actor = User::query()->findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);
        $stored = CatalogueProviderSetting::query()->get()->keyBy('provider_id');
        $result = [];
        foreach ($this->registry->all() as $id => $provider) {
            $setting = $stored->get($id);
            $config = $provider->validateConfig(array_replace($provider->defaultConfig(), $setting?->config ?? []));
            $result[$id] = [
                'id' => $id, 'name' => $provider->name(), 'version' => $provider->version(),
                'capabilities' => array_map(fn ($capability) => $capability->value, $provider->capabilities()),
                'requires_enrichment' => $provider->requiresEnrichment(),
                'enabled' => $setting?->enabled ?? ! ($provider instanceof GenerationCatalogueProvider), 'config' => $config,
                'generation' => $provider instanceof GenerationCatalogueProvider,
                'max_batch_size' => $config['max_batch_size'],
                'extensions' => $provider instanceof FileCatalogueProvider ? $provider->extensions() : [],
            ];
        }

        return $result;
    }

    public function update(User $actor, string $providerId, array $input): CatalogueProviderSetting
    {
        $provider = $this->registry->get($providerId);
        $data = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'max_batch_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_file_kib' => ['sometimes', 'integer', 'min:1', 'max:2048'],
        ])->validate();

        return DB::transaction(function () use ($actor, $provider, $data): CatalogueProviderSetting {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail() && $actor->is_system_owner, 403);
            $setting = $this->setting($provider, true);
            $config = array_replace($provider->defaultConfig(), $setting->config, array_diff_key($data, ['enabled' => true]));
            $config['max_batch_size'] = (int) $config['max_batch_size'];
            if (isset($config['max_file_kib'])) {
                $config['max_file_kib'] = (int) $config['max_file_kib'];
            }
            $setting->enabled = (bool) $data['enabled'];
            $setting->config = $provider->validateConfig($config);
            $setting->updated_by = $actor->id;
            $setting->save();
            AuditLog::record('catalogue.provider.updated', $actor);

            return $setting;
        }, 3);
    }

    /** Called inside the import transaction, so disabling serializes with staging. */
    public function enabled(CatalogueProvider $provider, bool $lock = false): CatalogueProviderSetting
    {
        $setting = $this->setting($provider, $lock);
        if (! $setting->enabled) {
            throw ValidationException::withMessages(['provider_id' => 'This provider is disabled. Ask a system owner to enable it before continuing.']);
        }

        return $setting;
    }

    private function setting(CatalogueProvider $provider, bool $lock): CatalogueProviderSetting
    {
        // createOrFirst handles two authors initializing the same built-in adapter.
        $setting = CatalogueProviderSetting::query()->firstOrCreate(
            ['provider_id' => $provider->id()],
            ['enabled' => ! ($provider instanceof GenerationCatalogueProvider), 'config' => $provider->defaultConfig()],
        );
        if ($lock) {
            $setting = CatalogueProviderSetting::query()->lockForUpdate()->findOrFail($setting->id);
        }
        $setting->config = $provider->validateConfig(array_replace($provider->defaultConfig(), $setting->config));

        return $setting;
    }
}
