<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Validation\ValidationException;
use LogicException;

final class CatalogueProviderRegistry
{
    /** @return array<string, CatalogueProvider> */
    public function all(): array
    {
        $providers = [];
        foreach (config('catalogue_providers.providers', []) as $class) {
            $provider = app($class);
            if (! $provider instanceof CatalogueProvider || isset($providers[$provider->id()])) {
                throw new LogicException('Catalogue provider registrations must have unique identifiers and implement CatalogueProvider.');
            }
            if (! preg_match('/\A[a-z][a-z0-9_-]{0,49}\z/', $provider->id())
                || trim($provider->version()) === '' || mb_strlen($provider->version()) > 50) {
                throw new LogicException('Catalogue providers need a route-safe identifier and a nonempty version of at most 50 characters.');
            }
            $providers[$provider->id()] = $provider;
        }

        return $providers;
    }

    public function get(string $id): CatalogueProvider
    {
        return $this->all()[$id] ?? throw ValidationException::withMessages([
            'provider' => 'Choose a registered catalogue provider.',
        ]);
    }

    public function descriptors(): array
    {
        return array_map(fn (CatalogueProvider $provider): array => [
            'id' => $provider->id(),
            'name' => $provider->name(),
            'version' => $provider->version(),
            'capabilities' => array_map(fn (ProviderCapability $capability): string => $capability->value, $provider->capabilities()),
            'requires_enrichment' => $provider->requiresEnrichment(),
            'extensions' => $provider instanceof FileCatalogueProvider ? $provider->extensions() : [],
            'default_config' => $provider->defaultConfig(),
        ], $this->all());
    }
}
