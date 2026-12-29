<?php

use App\Models\ChapterImage;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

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
    Schema::create('category', function (Blueprint $table) {
        $table->id();
        $table->string('title')->nullable();
    });
    foreach (['book' => ['book_chapters', 'book_id', 'book_contents', 'book_chapters_id'], 'topics2' => ['topics2_chapters', 'topics2_id', 'topics2_contents', 'topics2_chapters_id']] as $table => [$chapters, $parentKey, $contents, $chapterKey]) {
        Schema::create($table, function (Blueprint $t) {
            $t->id();
            $t->integer('book_category_id');
            $t->string('title');
            $t->string('url')->nullable();
            $t->string('url_pdf')->nullable();
        });
        Schema::create($chapters, function (Blueprint $t) use ($parentKey) {
            $t->id();
            $t->integer($parentKey);
            $t->integer('parent_id')->nullable();
            $t->string('title');
            $t->integer('seq')->default(0);
        });
        Schema::create($contents, function (Blueprint $t) use ($chapterKey) {
            $t->id();
            $t->integer($chapterKey);
            $t->text('content')->nullable();
            $t->integer('page')->default(1);
        });

        // Chapter 1 > 2 > 3, and 4 on its own; book/topic 2 with chapter 5 is never touched.
        DB::table('category')->insertOrIgnore([['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B']]);
        DB::table($table)->insert([['id' => 1, 'book_category_id' => 1, 'title' => 'X'], ['id' => 2, 'book_category_id' => 2, 'title' => 'Y']]);
        foreach ([[1, 1, null], [2, 1, 1], [3, 1, 2], [4, 1, null], [5, 2, null]] as [$id, $owner, $parent]) {
            DB::table($chapters)->insert(['id' => $id, $parentKey => $owner, 'parent_id' => $parent, 'title' => "Bab {$id}"]);
        }
    }

    Storage::fake('r2');
    config(['filesystems.disks.r2' => ['key' => 'k', 'secret' => 's', 'bucket' => 'b', 'endpoint' => 'https://r2.test', 'url' => 'https://img.test'] + config('filesystems.disks.r2')]);

    $this->actingAs(User::factory()->create());

    $this->upload = fn (array $files, string $owner = 'book', int $chapter = 1) => $this->post('/chapter-images', ['owner_type' => $owner, 'chapter_id' => $chapter, 'images' => $files], ['Accept' => 'application/json']);
    $this->addImage = function (string $owner, int $chapter, int $seq = 1): ChapterImage {
        $path = "chapters/{$owner}/{$chapter}/".fake()->uuid().'.webp';
        Storage::disk('r2')->put($path, 'x');

        return ChapterImage::create(['owner_type' => $owner, 'chapter_id' => $chapter, 'url' => "https://img.test/{$path}", 'width' => 1, 'height' => 1, 'seq' => $seq]);
    };
    $this->remaining = fn (): array => ChapterImage::orderBy('id')->get()->map(fn ($i) => "{$i->owner_type}:{$i->chapter_id}")->all();
});

it('stores uploaded pictures as WebP after the existing ones', function () {
    ($this->upload)([UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.png', 300, 400)])->assertOk()->assertJsonCount(2, 'images');
    ($this->upload)([UploadedFile::fake()->image('c.webp', 100, 100)])->assertOk()->assertJsonCount(3, 'images');

    $images = ChapterImage::orderBy('seq')->get();
    expect($images->pluck('seq')->all())->toBe([1, 2, 3])
        ->and($images[0]->only(['owner_type', 'chapter_id', 'width', 'height']))->toBe(['owner_type' => 'book', 'chapter_id' => 1, 'width' => 800, 'height' => 600])
        ->and(Storage::disk('r2')->allFiles())->toHaveCount(3);

    foreach ($images as $image) {
        expect($image->path())->toMatch('~^chapters/book/1/[0-9a-f-]{36}\.webp$~');
        $size = getimagesizefromstring(Storage::disk('r2')->get($image->path()));
        expect([$size[0], $size[1], $size['mime']])->toBe([$image->width, $image->height, 'image/webp']);
    }
});

it('shrinks large pictures without cropping and never enlarges small ones', function (int $width, int $height, array $expected) {
    ($this->upload)([UploadedFile::fake()->image('a.jpg', $width, $height)])->assertOk();

    expect(ChapterImage::sole()->only(['width', 'height']))->toBe(['width' => $expected[0], 'height' => $expected[1]]);
})->with([
    'wide' => [4000, 2000, [1600, 800]],
    'tall' => [1000, 3200, [500, 1600]],
    'small' => [600, 400, [600, 400]],
]);

/** Random pixels: the worst case for compression. */
function noisePicture(int $width, int $height): Imagick
{
    $image = new Imagick;
    $image->newImage($width, $height, 'black', 'png');
    $image->importImagePixels(0, 0, $width, $height, 'RGB', Imagick::PIXEL_CHAR, array_values(unpack('C*', random_bytes($width * $height * 3))));

    return $image;
}

it('compresses large uploads to at most 1 MB', function () {
    $photo = noisePicture(1600, 1200);
    $photo->setImageFormat('jpeg');
    $photo->setImageCompressionQuality(90);
    $upload = $photo->getImageBlob();
    expect(strlen($upload))->toBeGreaterThan(2 * 1024 * 1024);

    ($this->upload)([UploadedFile::fake()->createWithContent('a.jpg', $upload)])->assertOk();

    // Lower quality alone was not enough here, so it also got smaller, in the same ratio.
    $image = ChapterImage::sole();
    expect(Storage::disk('r2')->size($image->path()))->toBeLessThanOrEqual(1024 * 1024)
        ->and([$image->width, $image->height])->toBe([1280, 960]);
});

it('refuses a picture that stays above 1 MB, together with the files sent before it', function () {
    $frame = noisePicture(500, 500);
    $animation = new Imagick;
    foreach (range(1, 12) as $step) {
        $copy = clone $frame;
        $copy->rollImage($step * 37, $step * 11);
        $copy->setImageFormat('webp');
        $copy->setImageDelay(10);
        $animation->addImage($copy);
    }

    ($this->upload)([UploadedFile::fake()->image('ok.jpg'), UploadedFile::fake()->createWithContent('a.webp', $animation->getImagesBlob())])
        ->assertStatus(422)
        ->assertJsonPath('errors.images.0', 'Gambar masih di atas 1 MB setelah dikompres. Perkecil gambarnya, lalu coba lagi.');

    expect(ChapterImage::count())->toBe(0)->and(Storage::disk('r2')->allFiles())->toBe([]);
});

it('turns phone photos upright and drops their metadata', function () {
    $source = UploadedFile::fake()->image('a.jpg', 400, 200);
    $jpeg = file_get_contents($source->getPathname());
    // EXIF: orientation 6 (rotate 90°) and a camera name, inserted after the JPEG start marker.
    $tiff = "II*\0".pack('V', 8).pack('v', 2)
        .pack('vvVV', 0x010F, 2, 10, 38)
        .pack('vvVV', 0x0112, 3, 1, 6)
        .pack('V', 0)."RahasiaHP\0";
    $exif = "Exif\0\0".$tiff;
    $photo = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

    ($this->upload)([UploadedFile::fake()->createWithContent('foto.jpg', $photo)])->assertOk();

    $image = ChapterImage::sole();
    expect([$image->width, $image->height])->toBe([200, 400])
        ->and(Storage::disk('r2')->get($image->path()))->not->toContain('RahasiaHP')->not->toContain('EXIF');
});

it('rejects files that are not allowed', function (Closure $file, string $message) {
    ($this->upload)([$file()])->assertStatus(422)->assertJsonPath('errors', ['images.0' => [$message]]);

    expect(ChapterImage::count())->toBe(0)->and(Storage::disk('r2')->allFiles())->toBe([]);
})->with([
    'svg' => [fn () => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'), 'Format gambar harus JPG, PNG, atau WebP.'],
    // A real upload: fake files report the type of their name, not of their contents.
    'svg named jpg' => [function () {
        $path = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>');

        return new UploadedFile($path, 'a.jpg', 'image/jpeg', null, true);
    }, 'Format gambar harus JPG, PNG, atau WebP.'],
    'pdf' => [fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'Format gambar harus JPG, PNG, atau WebP.'],
    'too big' => [fn () => UploadedFile::fake()->image('a.jpg')->size(15361), 'Ukuran gambar maksimal 15 MB.'],
]);

it('rejects pictures with more than 12000 pixels on a side', function () {
    $wide = new Imagick;
    $wide->newImage(12001, 1, 'red', 'png');

    ($this->upload)([UploadedFile::fake()->createWithContent('a.png', $wide->getImageBlob())])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['images.0' => ['Gambar tidak bisa dibaca atau lebih dari 12000 piksel.']]);

    expect(ChapterImage::count())->toBe(0);
});

it('rejects more than ten files, unknown owners and missing chapters', function () {
    $file = UploadedFile::fake()->image('a.jpg', 10, 10);

    ($this->upload)(array_fill(0, 11, $file))->assertJsonValidationErrors('images');
    ($this->upload)([])->assertJsonValidationErrors('images');
    ($this->upload)([$file], 'topics3')->assertJsonValidationErrors('owner_type');
    ($this->upload)([$file], 'book', 99)->assertJsonValidationErrors('chapter_id');

    expect(ChapterImage::count())->toBe(0);
});

it('explains that R2 is not set up and saves nothing', function () {
    config(['filesystems.disks.r2.bucket' => null]);

    ($this->upload)([UploadedFile::fake()->image('a.jpg')])->assertStatus(503)
        ->assertJsonPath('message', 'Penyimpanan gambar (Cloudflare R2) belum diatur di server. Hubungi admin teknis.');

    expect(ChapterImage::count())->toBe(0);
});

it('saves no row when an upload fails halfway, and removes the files already sent', function () {
    $deleted = [];
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->twice()->andReturnUsing(function () {
        static $calls = 0;

        return ++$calls === 1 ? true : throw new RuntimeException('R2 down');
    });
    $disk->shouldReceive('delete')->twice()->andReturnUsing(function (string $path) use (&$deleted) {
        $deleted[] = $path;

        return true;
    });
    Storage::set('r2', $disk);

    ($this->upload)([UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')])->assertStatus(502);

    expect(ChapterImage::count())->toBe(0)->and($deleted)->toHaveCount(2);
});

it('removes the uploaded file when the row cannot be saved', function () {
    ChapterImage::creating(fn () => throw new RuntimeException('DB down'));

    ($this->upload)([UploadedFile::fake()->image('a.jpg')])->assertStatus(502);

    expect(Storage::disk('r2')->allFiles())->toBe([]);
    ChapterImage::flushEventListeners();
});

it('reorders only the pictures of that chapter', function () {
    [$a, $b, $c] = [($this->addImage)('book', 1, 1), ($this->addImage)('book', 1, 2), ($this->addImage)('book', 1, 3)];
    $other = ($this->addImage)('topics2', 1, 1);
    $reorder = fn (array $ids) => $this->putJson('/chapter-images/reorder', ['owner_type' => 'book', 'chapter_id' => 1, 'ids' => $ids]);

    $reorder([$c->id, $a->id, $b->id])->assertOk()->assertJsonPath('images.*.id', [$c->id, $a->id, $b->id]);

    $reorder([$a->id, $b->id, $other->id])->assertJsonValidationErrors('ids');
    $reorder([$a->id, $b->id])->assertJsonValidationErrors('ids');
    $reorder([$a->id, $a->id, $b->id])->assertStatus(422);

    expect(ChapterImage::ofChapter('book', 1)->pluck('seq', 'id')->all())->toBe([$c->id => 1, $a->id => 2, $b->id => 3])
        ->and($other->fresh()->seq)->toBe(1);
});

it('deletes one picture and closes the gap', function () {
    [$a, $b, $c] = [($this->addImage)('book', 1, 1), ($this->addImage)('book', 1, 2), ($this->addImage)('book', 1, 3)];

    $this->deleteJson("/chapter-images/{$b->id}")->assertOk()->assertJsonPath('images.*.seq', [1, 2])->assertJsonPath('images.*.id', [$a->id, $c->id]);

    Storage::disk('r2')->assertMissing($b->path());
    Storage::disk('r2')->assertExists($a->path());
});

it('still deletes the row when the file cannot be deleted', function () {
    $image = ($this->addImage)('book', 1);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('R2 down'));
    Storage::set('r2', $disk);

    $this->deleteJson("/chapter-images/{$image->id}")->assertOk();

    expect(ChapterImage::count())->toBe(0);
});

it('shows each chapter only its own pictures', function (string $owner, string $url, string $component) {
    ($this->addImage)('book', 1);
    ($this->addImage)('topics2', 1);
    ($this->addImage)($owner, 2);
    Schema::create('book_audio', fn (Blueprint $table) => $table->integer('book_content_id'));

    $this->get($url)->assertInertia(fn (Assert $page) => $page->component($component)->has('images', 1)->where('images.0.owner_type', $owner)->where('images.0.chapter_id', 1));
})->with([
    ['book', '/book/chapter/1/content', 'Book/Content'],
    ['topics2', '/topic2/chapter/1/content', 'Topic2/Content'],
]);

it('gives the chapter list the pages and pictures of a chapter as JSON', function (string $owner, string $url, string $table, string $key) {
    ($this->addImage)($owner, 1);
    ($this->addImage)($owner, 2);
    DB::table($table)->insert([[$key => 1, 'content' => 'dua', 'page' => 2], [$key => 1, 'content' => 'satu', 'page' => 1], [$key => 2, 'content' => 'lain', 'page' => 1]]);
    Schema::create('book_audio', fn (Blueprint $t) => $t->integer('book_content_id'));

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('contents.*.content', ['satu', 'dua'])
        ->assertJsonPath('images.*.chapter_id', [1]);
})->with([
    ['book', '/book/chapter/1/content', 'book_contents', 'book_chapters_id'],
    ['topics2', '/topic2/chapter/1/content', 'topics2_contents', 'topics2_chapters_id'],
]);

it('counts pages, pictures and empty chapters on the chapter list', function (string $owner, string $url, string $table, string $key) {
    Schema::table('category', function (Blueprint $t) {
        $t->integer('parent_id')->nullable();
        $t->string('type')->nullable();
        $t->integer('seq')->default(0);
    });
    Schema::table($owner, fn (Blueprint $t) => $t->integer('seq')->default(0));
    Schema::table($owner === 'book' ? 'book_chapters' : 'topics2_chapters', function (Blueprint $t) {
        $t->integer('video_category_id')->nullable();
        $t->integer('have_child')->default(0);
    });
    DB::table($owner === 'book' ? 'book_chapters' : 'topics2_chapters')->whereIn('id', [1, 2])->update(['have_child' => 1]);
    DB::table($owner === 'book' ? 'book_chapters' : 'topics2_chapters')
        ->insert(['id' => 6, $owner === 'book' ? 'book_id' : 'topics2_id' => 1, 'parent_id' => 99, 'title' => 'Induknya terhapus']);
    Schema::create('video_category', function (Blueprint $t) {
        $t->id();
        $t->integer('parent_id')->nullable();
        $t->integer('seq')->default(0);
    });
    foreach ([3, 3, 4, 5] as $chapter) {
        ($this->addImage)($owner, $chapter);
    }
    ($this->addImage)($owner === 'book' ? 'topics2' : 'book', 4);
    DB::table($table)->insert([[$key => 3, 'page' => 1], [$key => 3, 'page' => 2], [$key => 5, 'page' => 1]]);

    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('contentCounts', fn ($counts) => $counts->all() == [3 => 2])
        ->where('imageCounts', fn ($counts) => $counts->all() == [3 => 2, 4 => 1])
        ->where('emptyCounts', fn ($counts) => $counts->all() == [1 => 1]));
})->with([
    ['book', '/book/1', 'book_contents', 'book_chapters_id'],
    ['topics2', '/topic2/1', 'topics2_contents', 'topics2_chapters_id'],
]);

it('deletes pictures together with their chapter, book, topic or category', function (string $owner, string $url, array $left) {
    $other = $owner === 'book' ? 'topics2' : 'book';
    foreach ([1, 2, 3, 4, 5] as $chapter) {
        ($this->addImage)($owner, $chapter);
    }
    ($this->addImage)($other, 1);

    $this->delete($url)->assertRedirect();

    expect(($this->remaining)())->toBe([...array_map(fn ($id) => "{$owner}:{$id}", $left), "{$other}:1"])
        ->and(Storage::disk('r2')->allFiles())->toHaveCount(count($left) + 1);
})->with([
    'book chapter with sub-chapters' => ['book', '/book/chapter/1', [4, 5]],
    'book' => ['book', '/book/1', [5]],
    'book category' => ['book', '/book/category/1', [5]],
    'topic chapter with sub-chapters' => ['topics2', '/topic2/chapter/1', [4, 5]],
    'topic' => ['topics2', '/topic2/1', [5]],
    'topic category' => ['topics2', '/topic2/category/1', [5]],
]);

it('requires a login', function () {
    auth()->logout();

    $this->postJson('/chapter-images')->assertUnauthorized();
    $this->putJson('/chapter-images/reorder')->assertUnauthorized();
    $this->deleteJson('/chapter-images/1')->assertUnauthorized();
});
