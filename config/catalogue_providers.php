<?php

use App\Domain\Questions\Providers\CsvProvider;
use App\Domain\Questions\Providers\ExternalAiProvider;
use App\Domain\Questions\Providers\JsonProvider;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Domain\Questions\Providers\OpenTdbProvider;
use App\Domain\Questions\Providers\XlsxProvider;

return [
    // Only application code can register adapters. Database settings never name
    // executable classes, source URLs, or files to load.
    'providers' => [CsvProvider::class, JsonProvider::class, XlsxProvider::class, OpenTdbProvider::class, OpenAiProvider::class, ExternalAiProvider::class],
];
