<?php

use App\Models\ChapterImage;
use App\Support\R2;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Schema::create('chapter_images', function (Blueprint $table) {
        $table->id();
        $table->string('owner_type', 16);
        $table->integer('chapter_id');
        $table->string('url', 512);
        $table->integer('width')->nullable();
        $table->integer('height')->nullable();
        $table->integer('seq')->default(0);
    });
    foreach (['book_chapters', 'topics2_chapters'] as $chapters) {
        Schema::create($chapters, function (Blueprint $table) {
            $table->id();
            $table->integer('parent_id')->nullable();
        });
    }

    Storage::fake('r2');

    $this->addImage = function (string $owner, int $chapter, int $seq = 1): ChapterImage {
        $path = "chapters/{$owner}/{$chapter}/".fake()->uuid().'.webp';
        Storage::disk('r2')->put($path, 'x');

        return ChapterImage::create(['owner_type' => $owner, 'chapter_id' => $chapter, 'url' => "https://img.test/{$path}", 'seq' => $seq]);
    };
});

it('reads the file key from the URL, whatever the domain', function (string $url, ?string $path) {
    expect((new ChapterImage(['url' => $url]))->path())->toBe($path);
})->with([
    'custom domain' => ['https://img.example.com/chapters/book/12/abc-1.webp', 'chapters/book/12/abc-1.webp'],
    'r2.dev domain' => ['https://pub-1.r2.dev/chapters/topics2/7/abc.webp', 'chapters/topics2/7/abc.webp'],
    'bucket in the path' => ['https://id.example.com/masterlu-images/chapters/book/1/a.webp', 'chapters/book/1/a.webp'],
    'other folder' => ['https://img.example.com/slider/a.webp', null],
    'leaves the folder' => ['https://img.example.com/chapters/book/1/../../a.webp', null],
    'no file name' => ['https://img.example.com/chapters/book/1/', null],
]);

it('orders the pictures of one chapter by seq, then id', function () {
    $last = ($this->addImage)('book', 1, 2);
    $first = ($this->addImage)('book', 1, 1);
    $tie = ($this->addImage)('book', 1, 2);
    ($this->addImage)('book', 2);
    ($this->addImage)('topics2', 1);

    expect(ChapterImage::ofChapter('book', 1)->pluck('id')->all())->toBe([$first->id, $last->id, $tie->id]);
});

it('finds every level below a chapter in the right table', function () {
    DB::table('book_chapters')->insert([
        ['id' => 1, 'parent_id' => null],
        ['id' => 2, 'parent_id' => 1],
        ['id' => 3, 'parent_id' => 2],
        ['id' => 4, 'parent_id' => 1],
        ['id' => 5, 'parent_id' => null],
    ]);
    DB::table('topics2_chapters')->insert([['id' => 1, 'parent_id' => null], ['id' => 9, 'parent_id' => 1]]);

    expect(ChapterImage::chapterTreeIds('book', 1))->toEqualCanonicalizing([1, 2, 3, 4])
        ->and(ChapterImage::chapterTreeIds('book', 5))->toBe([5])
        ->and(ChapterImage::chapterTreeIds('topics2', 1))->toBe([1, 9]);
});

it('does not loop forever when chapters point at each other', function () {
    DB::table('book_chapters')->insert([['id' => 1, 'parent_id' => 2], ['id' => 2, 'parent_id' => 1]]);

    expect(ChapterImage::chapterTreeIds('book', 1))->toBe([1, 2]);
});

it('deletes rows and files of the given chapters only', function () {
    $gone = [($this->addImage)('book', 1), ($this->addImage)('book', 1, 2), ($this->addImage)('book', 2)];
    $kept = [($this->addImage)('book', 3), ($this->addImage)('topics2', 1)];

    ChapterImage::deleteFor('book', [1, 2, 99]);
    ChapterImage::deleteFor('book', []);

    expect(ChapterImage::pluck('id')->all())->toBe([$kept[0]->id, $kept[1]->id]);
    foreach ($gone as $image) {
        Storage::disk('r2')->assertMissing($image->path());
    }
    foreach ($kept as $image) {
        Storage::disk('r2')->assertExists($image->path());
    }
});

it('logs a file it cannot delete and carries on with the rest', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->once()->with('a.webp')->andThrow(new RuntimeException('R2 down'));
    $disk->shouldReceive('delete')->once()->with('b.webp')->andReturnTrue();
    Storage::set('r2', $disk);
    Log::spy();

    R2::delete(['a.webp', null, 'b.webp']);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['path' => 'a.webp', 'error' => 'R2 down']);
});
