<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

abstract class AbstractFileProvider implements FileCatalogueProvider
{
    public function version(): string
    {
        return '1';
    }

    public function capabilities(): array
    {
        return [ProviderCapability::Import];
    }

    public function requiresEnrichment(): bool
    {
        return false;
    }

    public function defaultConfig(): array
    {
        return ['max_batch_size' => 500, 'max_file_kib' => 2048];
    }

    public function validateConfig(array $config): array
    {
        return Validator::make(array_replace($this->defaultConfig(), $config), [
            'max_batch_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_file_kib' => ['required', 'integer', 'min:1', 'max:2048'],
        ])->validate();
    }

    public function normalize(array $raw): array
    {
        return FileQuestionSchema::normalize($raw);
    }

    public function sourceFingerprint(array $raw): string
    {
        return FileQuestionSchema::fingerprint($raw);
    }

    public function provenance(array $raw): array
    {
        return [
            'provider' => $this->id(),
            'provider_version' => $this->version(),
            'source' => is_string($raw['source'] ?? null) ? $raw['source'] : null,
            'licence' => is_string($raw['licence'] ?? null) ? $raw['licence'] : null,
            'transformations' => ['Column mapping and whitespace normalization'],
        ];
    }

    protected function readFile(UploadedFile $file, int $maxFileKiB): string
    {
        if (! in_array(strtolower($file->getClientOriginalExtension()), $this->extensions(), true)) {
            $this->fail('Upload a '.implode(' or ', $this->extensions()).' file. Legacy .xls workbooks are not supported.');
        }
        $limit = max(1, min(2048, $maxFileKiB)) * 1024;
        if (! $file->isValid() || $file->getSize() > $limit) {
            $this->fail('The import file must be a valid upload no larger than '.($limit / 1024).' KiB.');
        }
        $contents = file_get_contents($file->getRealPath(), false, null, 0, $limit + 1);
        if ($contents === false || strlen($contents) > $limit || $contents === '') {
            $this->fail('The import file is empty, unreadable, or larger than the upload limit.');
        }

        return $contents;
    }

    protected function textFile(UploadedFile $file, int $maxFileKiB): string
    {
        $contents = $this->readFile($file, $maxFileKiB);
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            $this->fail('Save the import as UTF-8 text without null bytes.');
        }

        return $contents;
    }

    protected function rowLimit(int $maxRows): int
    {
        return max(1, min(1000, $maxRows));
    }

    protected function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
