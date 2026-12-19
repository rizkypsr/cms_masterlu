<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A picture of a book or Topik 2 chapter, stored in Cloudflare R2.
 *
 * The table is created by the API's Prisma migration, not by the CMS. It has no foreign keys, so every path that
 * deletes chapters has to call deleteFor().
 */
class ChapterImage extends Model
{
    /** `owner_type` values the API reads, with the chapter model each one points at. */
    public const OWNERS = [
        'book' => BookChapter::class,
        'topics2' => Topic2Chapter::class,
    ];

    public const DISK = 'r2';

    protected $table = 'chapter_images';

    public $timestamps = false;

    protected $fillable = [
        'owner_type',
        'chapter_id',
        'url',
        'width',
        'height',
        'seq',
    ];

    protected function casts(): array
    {
        return [
            'chapter_id' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'seq' => 'integer',
        ];
    }

    public function scopeOfChapter(Builder $query, string $ownerType, int $chapterId): Builder
    {
        return $query->where('owner_type', $ownerType)
            ->where('chapter_id', $chapterId)
            ->orderBy('seq')
            ->orderBy('id');
    }

    /**
     * Delete the pictures of the given chapters: rows first, then files.
     *
     * @param  iterable<int>  $chapterIds
     */
    public static function deleteFor(string $ownerType, iterable $chapterIds): void
    {
        foreach (collect($chapterIds)->chunk(1000) as $ids) {
            $images = self::where('owner_type', $ownerType)->whereIn('chapter_id', $ids)->get();

            self::whereKey($images->modelKeys())->delete();
            self::deleteFiles($images->map->path());
        }
    }

    /**
     * The chapter itself and every chapter below it.
     *
     * @return list<int>
     */
    public static function chapterTreeIds(string $ownerType, int $chapterId): array
    {
        $ids = [$chapterId];
        $level = $ids;

        while ($level !== []) {
            $level = self::OWNERS[$ownerType]::whereIn('parent_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /**
     * A file that cannot be deleted is only logged: a leftover file is harmless, a row without a file is a broken picture.
     *
     * @param  iterable<string|null>  $paths
     */
    public static function deleteFiles(iterable $paths): void
    {
        foreach ($paths as $path) {
            if ($path === null) {
                continue;
            }

            try {
                Storage::disk(self::DISK)->delete($path);
            } catch (Throwable $e) {
                Log::warning('Chapter image file not deleted from R2', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The file's key in the bucket, read from the URL so it still works after the public domain changes.
     */
    public function path(): ?string
    {
        return preg_match('~chapters/[a-z0-9]+/\d+/[^/?#]+$~', $this->url, $m) ? $m[0] : null;
    }
}
