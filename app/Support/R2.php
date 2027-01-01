<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Imagick;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Throwable;

/**
 * Uploads stored in Cloudflare R2.
 */
class R2
{
    public const DISK = 'r2';

    private const MAX_BYTES = 1024 * 1024;

    /** Longest side and WebP quality, tried in this order until the result fits in MAX_BYTES. */
    private const STEPS = [[1600, 82], [1600, 70], [1280, 70], [1024, 60]];

    public static function isConfigured(): bool
    {
        $disk = config('filesystems.disks.'.self::DISK);

        return collect(['key', 'secret', 'bucket', 'endpoint', 'url'])->every(fn (string $name) => filled($disk[$name] ?? null));
    }

    /**
     * Upload under a name that is never reused, which makes a year of caching safe.
     *
     * @param  string|resource  $contents
     */
    public static function put(string $path, mixed $contents, string $contentType): void
    {
        Storage::disk(self::DISK)->put($path, $contents, [
            'ContentType' => $contentType,
            'CacheControl' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * A file that cannot be deleted is only logged: a leftover file is harmless, a row without a file is a broken picture.
     *
     * @param  iterable<string|null>  $paths
     */
    public static function delete(iterable $paths): void
    {
        foreach ($paths as $path) {
            if ($path === null) {
                continue;
            }

            try {
                Storage::disk(self::DISK)->delete($path);
            } catch (Throwable $e) {
                Log::warning('File not deleted from R2', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * At most 1600×1600 and 1 MB, without cropping or enlarging, upright, and without the camera's metadata (phones store GPS).
     *
     * @param  string  $field  the form field that gets the error when the picture stays too large
     * @return array{0: string, 1: int, 2: int} contents, width, height
     */
    public static function toWebp(UploadedFile $file, string $field): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'img');

        try {
            foreach (self::STEPS as [$side, $quality]) {
                $image = Image::load($file->getPathname())->fit(Fit::Max, $side, $side);

                // GD drops metadata by itself. The colour profile stays, or wide-gamut photos change colour.
                $native = $image->image();
                if ($native instanceof Imagick) {
                    foreach (array_diff($native->getImageProfiles('*', false), ['icc', 'icm']) as $profile) {
                        $native->removeImageProfile($profile);
                    }
                }

                $image->format('webp')->quality($quality)->save($tmp);
                $contents = file_get_contents($tmp);

                if (strlen($contents) <= self::MAX_BYTES) {
                    [$width, $height] = getimagesize($tmp);

                    return [$contents, $width, $height];
                }
            }

            throw ValidationException::withMessages([$field => 'Gambar masih di atas 1 MB setelah dikompres. Perkecil gambarnya, lalu coba lagi.']);
        } finally {
            @unlink($tmp);
        }
    }
}
