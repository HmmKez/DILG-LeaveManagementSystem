<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Attachments and signatures live on the private `local` disk (storage/app/private)
 * and are served only through authenticated routes (flaws S4, C8).
 *
 * Files uploaded before this change are still on the `public` disk until
 * `php artisan files:make-private` is run. Every read goes through resolve(),
 * which looks on the private disk first and then on the public disk, so the
 * application works the same before and after the move.
 */
class PrivateFiles
{
    public const DISK = 'local';

    public static function store(UploadedFile $file, string $directory): string
    {
        return $file->store($directory, self::DISK);
    }

    public static function storeAs(UploadedFile $file, string $directory, string $name): string
    {
        return $file->storeAs($directory, $name, self::DISK);
    }

    /**
     * Absolute path of a stored file, or null if it cannot be found.
     * Used for streaming downloads and for embedding images in PDFs.
     */
    public static function absolutePath(?string $path): ?string
    {
        if (! $path || str_contains($path, '..')) {
            return null;
        }

        $path = ltrim($path, '/');

        foreach ([self::DISK, 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->path($path);
            }
        }

        // Very old rows stored a path relative to public/ (e.g. "signatures/x.png").
        $legacy = public_path($path);

        return is_file($legacy) ? $legacy : null;
    }

    public static function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
        Storage::disk('public')->delete($path);
    }
}
