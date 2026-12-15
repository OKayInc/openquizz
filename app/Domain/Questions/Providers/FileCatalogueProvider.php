<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Http\UploadedFile;

interface FileCatalogueProvider extends CatalogueProvider
{
    /** @return array<array> Original source rows, without question validation. */
    public function parse(UploadedFile $file, int $maxRows = 500, int $maxFileKiB = 2048): array;

    public function extensions(): array;

    /** @return array{filename: string, content_type: string, contents: string} */
    public function template(): array;
}
