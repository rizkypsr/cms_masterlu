<?php

namespace App\Http\Controllers;

use App\Models\ChapterImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Imagick;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Throwable;

/**
 * Pictures of a book or Topik 2 chapter. Every action answers with the chapter's current list of pictures as JSON.
 */
class ChapterImageController extends Controller
{
    private const MAX_BYTES = 1024 * 1024;

    /** Longest side and WebP quality, tried in this order until the result fits in MAX_BYTES. */
    private const STEPS = [[1600, 82], [1600, 70], [1280, 70], [1024, 60]];

    public function store(Request $request): JsonResponse
    {
        [$ownerType, $chapterId] = $this->validateChapter($request);

        $request->validate([
            'images' => 'required|array|min:1|max:10',
            // Very large pixel counts run PHP out of memory while decoding, whatever the file size.
            'images.*' => ['bail', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360', 'dimensions:max_width=12000,max_height=12000'],
        ], [
            'images.required' => 'Pilih minimal satu gambar.',
            'images.max' => 'Maksimal 10 gambar sekali kirim.',
            'images.*.file' => 'Gambar gagal terkirim. Coba lagi.',
            'images.*.uploaded' => 'Gambar gagal terkirim. Ukurannya mungkin melebihi batas server.',
            'images.*.mimes' => 'Format gambar harus JPG, PNG, atau WebP.',
            'images.*.max' => 'Ukuran gambar maksimal 15 MB.',
            'images.*.dimensions' => 'Gambar tidak bisa dibaca atau lebih dari 12000 piksel.',
        ]);

        if (! $this->storageIsConfigured()) {
            return response()->json(['message' => 'Penyimpanan gambar (Cloudflare R2) belum diatur di server. Hubungi admin teknis.'], 503);
        }

        $uploaded = [];

        try {
            foreach ($request->file('images') as $file) {
                $path = "chapters/{$ownerType}/{$chapterId}/".Str::uuid().'.webp';
                [$contents, $width, $height] = $this->toWebp($file);

                // Listed before the upload, so a file that arrived despite an error is cleaned up too.
                $uploaded[$path] = ['width' => $width, 'height' => $height];

                // A year of caching is safe: a new picture always gets a new name.
                Storage::disk(ChapterImage::DISK)->put($path, $contents, [
                    'ContentType' => 'image/webp',
                    'CacheControl' => 'public, max-age=31536000, immutable',
                ]);
            }

            DB::transaction(function () use ($uploaded, $ownerType, $chapterId): void {
                $seq = (int) ChapterImage::ofChapter($ownerType, $chapterId)->lockForUpdate()->get()->max('seq');

                foreach ($uploaded as $path => $size) {
                    ChapterImage::create([
                        'owner_type' => $ownerType,
                        'chapter_id' => $chapterId,
                        'url' => Storage::disk(ChapterImage::DISK)->url($path),
                        'seq' => ++$seq,
                        ...$size,
                    ]);
                }
            });
        } catch (ValidationException $e) {
            ChapterImage::deleteFiles(array_keys($uploaded));

            throw $e;
        } catch (Throwable $e) {
            report($e);
            ChapterImage::deleteFiles(array_keys($uploaded));

            return response()->json(['message' => 'Gambar gagal disimpan. Coba lagi, atau hubungi admin teknis kalau tetap gagal.'], 502);
        }

        return $this->images($ownerType, $chapterId);
    }

    public function reorder(Request $request): JsonResponse
    {
        [$ownerType, $chapterId] = $this->validateChapter($request);
        $ids = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|distinct',
        ])['ids'];

        DB::transaction(function () use ($ids, $ownerType, $chapterId): void {
            $images = ChapterImage::ofChapter($ownerType, $chapterId)->lockForUpdate()->get()->keyBy('id');

            if ($images->count() !== count($ids) || $images->only($ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'Daftar gambar sudah berubah. Muat ulang halaman, lalu coba lagi.']);
            }

            foreach (array_values($ids) as $index => $id) {
                $images[$id]->update(['seq' => $index + 1]);
            }
        });

        return $this->images($ownerType, $chapterId);
    }

    public function destroy(ChapterImage $image): JsonResponse
    {
        DB::transaction(function () use ($image): void {
            $image->delete();

            ChapterImage::ofChapter($image->owner_type, $image->chapter_id)->get()
                ->each(fn (ChapterImage $rest, int $index) => $rest->update(['seq' => $index + 1]));
        });

        ChapterImage::deleteFiles([$image->path()]);

        return $this->images($image->owner_type, $image->chapter_id);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function validateChapter(Request $request): array
    {
        $ownerType = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(array_keys(ChapterImage::OWNERS))],
        ])['owner_type'];

        $chapterId = $request->validate([
            'chapter_id' => ['required', 'integer', Rule::exists(ChapterImage::OWNERS[$ownerType], 'id')],
        ], ['chapter_id.exists' => 'Bab tidak ditemukan.'])['chapter_id'];

        return [$ownerType, (int) $chapterId];
    }

    private function storageIsConfigured(): bool
    {
        $disk = config('filesystems.disks.'.ChapterImage::DISK);

        return collect(['key', 'secret', 'bucket', 'endpoint', 'url'])->every(fn (string $name) => filled($disk[$name] ?? null));
    }

    /**
     * At most 1600×1600 and 1 MB, without cropping or enlarging, upright, and without the camera's metadata (phones store GPS).
     *
     * @return array{0: string, 1: int, 2: int} contents, width, height
     */
    private function toWebp(UploadedFile $file): array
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

            throw ValidationException::withMessages(['images' => 'Gambar masih di atas 1 MB setelah dikompres. Perkecil gambarnya, lalu coba lagi.']);
        } finally {
            @unlink($tmp);
        }
    }

    private function images(string $ownerType, int $chapterId): JsonResponse
    {
        return response()->json(['images' => ChapterImage::ofChapter($ownerType, $chapterId)->get()]);
    }
}
