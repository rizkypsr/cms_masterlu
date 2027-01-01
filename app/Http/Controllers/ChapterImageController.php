<?php

namespace App\Http\Controllers;

use App\Models\ChapterImage;
use App\Support\R2;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pictures of a book or Topik 2 chapter. Every action answers with the chapter's current list of pictures as JSON.
 */
class ChapterImageController extends Controller
{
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

        if (! R2::isConfigured()) {
            return response()->json(['message' => 'Penyimpanan gambar (Cloudflare R2) belum diatur di server. Hubungi admin teknis.'], 503);
        }

        $uploaded = [];

        try {
            foreach ($request->file('images') as $file) {
                $path = "chapters/{$ownerType}/{$chapterId}/".Str::uuid().'.webp';
                [$contents, $width, $height] = R2::toWebp($file, 'images');

                // Listed before the upload, so a file that arrived despite an error is cleaned up too.
                $uploaded[$path] = ['width' => $width, 'height' => $height];

                R2::put($path, $contents, 'image/webp');
            }

            DB::transaction(function () use ($uploaded, $ownerType, $chapterId): void {
                $seq = (int) ChapterImage::ofChapter($ownerType, $chapterId)->lockForUpdate()->get()->max('seq');

                foreach ($uploaded as $path => $size) {
                    ChapterImage::create([
                        'owner_type' => $ownerType,
                        'chapter_id' => $chapterId,
                        'url' => Storage::disk(R2::DISK)->url($path),
                        'seq' => ++$seq,
                        ...$size,
                    ]);
                }
            });
        } catch (ValidationException $e) {
            R2::delete(array_keys($uploaded));

            throw $e;
        } catch (Throwable $e) {
            report($e);
            R2::delete(array_keys($uploaded));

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

        R2::delete([$image->path()]);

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

    private function images(string $ownerType, int $chapterId): JsonResponse
    {
        return response()->json(['images' => ChapterImage::ofChapter($ownerType, $chapterId)->get()]);
    }
}
