<?php

namespace App\Domain\Identity;

use App\Models\CatalogueApiToken;
use SensitiveParameter;

final readonly class IssuedCatalogueApiToken
{
    public function __construct(
        public CatalogueApiToken $token,
        #[SensitiveParameter] public string $plainTextToken,
    ) {}
}
