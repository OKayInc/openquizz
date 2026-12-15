<?php

namespace App\Domain\Questions\Providers;

interface RemoteCatalogueProvider extends CatalogueProvider
{
    public function validateParameters(array $parameters): array;

    public function maxPageSize(): int;

    public function fetchPage(array $parameters, array $state = []): ProviderPage;
}
