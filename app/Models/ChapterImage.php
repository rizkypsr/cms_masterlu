<?php

namespace App\Models;

use App\Support\R2;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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
            R2::delete($images->map->path());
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
     * The file's key in the bucket, read from the URL so it still works after the public domain changes.
     */
    public function path(): ?string
    {
        return preg_match('~chapters/[a-z0-9]+/\d+/[^/?#]+$~', $this->url, $m) ? $m[0] : null;
    }
}
