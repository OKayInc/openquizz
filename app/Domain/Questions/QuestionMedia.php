<?php

namespace App\Domain\Questions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class QuestionMedia
{
    public const DISK = 'question_media';

    public const MAX_PROMPT_IMAGES = 8;

    public static function rules(): array
    {
        return [
            'file', 'image', 'mimetypes:image/jpeg,image/png,image/webp',
            'max:2048', 'dimensions:max_width=4096,max_height=4096',
        ];
    }

    public static function digest(UploadedFile $file): string
    {
        $digest = hash_file('sha256', $file->getPathname());
        if ($digest === false) {
            throw new RuntimeException('Unable to read uploaded image.');
        }

        return $digest;
    }

    /**
     * Only call after validating the upload. The caller tracks newly written
     * files so an aborted database transaction can remove them.
     */
    public static function store(UploadedFile $file, array &$written): array
    {
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('Unsupported image format.'),
        };
        $path = Str::uuid().'.'.$extension;
        $written[] = $path;
        if (Storage::disk(self::DISK)->putFileAs('', $file, $path) === false) {
            throw new RuntimeException('Unable to store uploaded image.');
        }

        return [
            'path' => $path,
            'mime' => $mime,
            'size_bytes' => $file->getSize(),
            'sha256' => self::digest($file),
        ];
    }

    public static function copyFile(string $source, string $mime, array &$written): string
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($source)) {
            throw ValidationException::withMessages(['question_ids' => 'A selected question has a missing image. Restore or remove it before copying.']);
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('Unsupported stored image format.'),
        };
        $path = Str::uuid().'.'.$extension;
        $written[] = $path;
        if (! $disk->copy($source, $path)) {
            throw new RuntimeException('Unable to copy question image.');
        }

        return $path;
    }

    public static function optionAttributes(?array $image): array
    {
        return [
            'image_path' => $image['path'] ?? null,
            'image_mime' => $image['mime'] ?? null,
            'image_size_bytes' => $image['size_bytes'] ?? null,
            'image_sha256' => $image['sha256'] ?? null,
        ];
    }

    public static function remove(array $paths): void
    {
        foreach (array_unique(array_filter($paths)) as $path) {
            try {
                if (! Storage::disk(self::DISK)->delete($path)) {
                    Log::warning('Could not delete unreferenced question media.', ['path' => $path]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public static function response(string $path, string $mime): StreamedResponse
    {
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, basename($path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }
}
