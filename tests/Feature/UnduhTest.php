<?php

use App\Models\Unduh;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Schema::create('category', function (Blueprint $table) {
        $table->id();
        $table->string('title')->nullable();
    });
    Schema::create('unduh', function (Blueprint $table) {
        $table->id();
        $table->integer('unduh_category_id')->nullable();
        $table->text('title')->nullable();
        $table->integer('is_pdf')->nullable();
        $table->text('cover')->nullable();
        $table->text('url')->nullable();
        $table->text('link_url')->nullable();
        $table->integer('seq')->nullable();
    });
    DB::table('category')->insert(['id' => 1, 'title' => 'A']);

    Storage::fake('r2');
    config(['filesystems.disks.r2' => ['key' => 'k', 'secret' => 's', 'bucket' => 'b', 'endpoint' => 'https://r2.test', 'url' => 'https://img.test'] + config('filesystems.disks.r2')]);

    $this->actingAs(User::factory()->create());
    $this->form = fn (array $extra = []) => ['unduh_category_id' => 1, 'title' => 'Buku', 'link_url' => '', 'seq' => 1, ...$extra];
    $this->pdf = fn () => UploadedFile::fake()->createWithContent('buku.pdf', "%PDF-1.4\n%%EOF");
    $this->key = fn (?string $url) => preg_match('~unduh/[0-9a-f-]{36}\.\w+$~', (string) $url, $match) ? $match[0] : null;
});

it('stores a new cover and PDF in R2', function () {
    $this->post('/unduh', ($this->form)(['cover' => UploadedFile::fake()->image('a.jpg', 3000, 1500), 'url' => ($this->pdf)()]))->assertSessionHasNoErrors();

    $item = Unduh::sole();
    $size = getimagesizefromstring(Storage::disk('r2')->get(($this->key)($item->cover)));
    expect([$size[0], $size[1], $size['mime']])->toBe([1600, 800, 'image/webp'])
        ->and(Storage::disk('r2')->get(($this->key)($item->url)))->toStartWith('%PDF')
        ->and($item->is_pdf)->toBeTrue();
});

it('replaces only the file that was sent and deletes the old one', function () {
    $this->post('/unduh', ($this->form)(['cover' => UploadedFile::fake()->image('a.jpg'), 'url' => ($this->pdf)()]))->assertSessionHasNoErrors();
    $old = Unduh::sole();

    $this->post("/unduh/{$old->id}", ($this->form)(['cover' => UploadedFile::fake()->image('b.png')]))->assertSessionHasNoErrors();

    $new = Unduh::sole();
    expect($new->cover)->not->toBe($old->cover)->and($new->url)->toBe($old->url);
    Storage::disk('r2')->assertMissing(($this->key)($old->cover));
    Storage::disk('r2')->assertExists([($this->key)($new->cover), ($this->key)($new->url)]);
});

it('keeps covers from before R2 until they are replaced', function () {
    $legacy = 'https://cms.masterluindonesia.com/assets/upload/unduh/tidak-ada.jpg';
    $item = Unduh::create(['unduh_category_id' => 1, 'title' => 'Lama', 'cover' => $legacy, 'seq' => 1]);

    $this->post("/unduh/{$item->id}", ($this->form)())->assertSessionHasNoErrors();
    expect($item->refresh()->cover)->toBe($legacy);

    $this->post("/unduh/{$item->id}", ($this->form)(['cover' => UploadedFile::fake()->image('b.png')]))->assertSessionHasNoErrors();
    Storage::disk('r2')->assertExists(($this->key)($item->refresh()->cover));
});

it('deletes the files together with the item', function () {
    $this->post('/unduh', ($this->form)(['cover' => UploadedFile::fake()->image('a.jpg'), 'url' => ($this->pdf)()]));
    $this->delete('/unduh/'.Unduh::sole()->id)->assertSessionHasNoErrors();

    expect(Unduh::count())->toBe(0)->and(Storage::disk('r2')->allFiles())->toBe([]);
});

it('explains a failed upload and keeps the old cover', function () {
    $item = Unduh::create(['unduh_category_id' => 1, 'title' => 'Lama', 'cover' => 'https://img.test/unduh/x.webp', 'seq' => 1]);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('url')->andReturnUsing(fn ($path) => "https://img.test/{$path}");
    $disk->shouldReceive('put')->andThrow(new RuntimeException('R2 down'));
    $disk->shouldReceive('delete')->once();
    Storage::set('r2', $disk);

    $this->post("/unduh/{$item->id}", ($this->form)(['cover' => UploadedFile::fake()->image('b.png')]))->assertSessionHasErrors('cover');

    expect($item->refresh()->cover)->toBe('https://img.test/unduh/x.webp')->and($item->title)->toBe('Lama');
});

it('explains that R2 is not set up, but still saves items without files', function () {
    config(['filesystems.disks.r2.key' => null]);

    $this->post('/unduh', ($this->form)(['cover' => UploadedFile::fake()->image('a.jpg')]))->assertSessionHasErrors('cover');
    $this->post('/unduh', ($this->form)(['link_url' => 'https://drive.google.com/x']))->assertSessionHasNoErrors();

    expect(Unduh::count())->toBe(1);
});

it('keeps a file that another item still uses', function () {
    $this->post('/unduh', ($this->form)(['cover' => UploadedFile::fake()->image('a.jpg')]));
    $first = Unduh::sole();
    $second = Unduh::create([...$first->only(['unduh_category_id', 'title', 'cover']), 'seq' => 2]);

    $this->delete("/unduh/{$first->id}");
    Storage::disk('r2')->assertExists(($this->key)($second->cover));

    $this->delete("/unduh/{$second->id}");
    Storage::disk('r2')->assertMissing(($this->key)($second->cover));
});

describe('unduh:move-to-r2', function () {
    beforeEach(function () {
        config(['filesystems.disks.r2.url' => 'https://img.test']);
        $this->freezeTime();
        $this->undo = storage_path('app/private/unduh-kembalikan-'.now()->format('Ymd-His').'.sql');
        $this->old = 'https://cms.test/assets/upload/unduh/';
        $this->broken = false;
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/assets/upload/unduh/')) {
                return str_contains($url, 'hilang') ? Http::response('', 404) : Http::response("%PDF-1.4 {$url}");
            }

            return Http::response($this->broken ? '%PDF-1.4 rusak' : Storage::disk('r2')->get(($this->key)($url)));
        });
        Unduh::create(['unduh_category_id' => 1, 'title' => 'A', 'cover' => $this->old.'a.JPG', 'url' => $this->old.'a.pdf', 'seq' => 1]);
        Unduh::create(['unduh_category_id' => 1, 'title' => 'B', 'cover' => $this->old.'a.JPG', 'url' => '', 'link_url' => 'https://drive.test/x.pdf', 'seq' => 2]);
    });

    afterEach(fn () => @unlink($this->undo));

    it('changes nothing without --execute', function () {
        $before = Unduh::all()->toArray();
        $this->artisan('unduh:move-to-r2')->assertSuccessful();

        expect(Unduh::all()->toArray())->toBe($before)->and(Storage::disk('r2')->allFiles())->toBe([]);
    });

    it('copies every file unchanged, once, and can be undone', function () {
        $before = Unduh::all()->toArray();
        $this->artisan('unduh:move-to-r2 --execute')->assertSuccessful();

        [$a, $b] = Unduh::orderBy('id')->get()->all();
        expect(Storage::disk('r2')->allFiles())->toHaveCount(2)
            ->and($b->cover)->toBe($a->cover)->toEndWith('.jpg')
            ->and(Storage::disk('r2')->get(($this->key)($a->url)))->toBe("%PDF-1.4 {$this->old}a.pdf")
            ->and($b->link_url)->toBe('https://drive.test/x.pdf');

        $this->artisan('unduh:move-to-r2 --execute')->assertSuccessful();
        expect(Storage::disk('r2')->allFiles())->toHaveCount(2);

        DB::unprepared(file_get_contents($this->undo));
        expect(Unduh::all()->toArray())->toBe($before);
    });

    it('keeps the old address when the copy differs or the original is missing', function () {
        $this->broken = true;
        Unduh::query()->where('title', 'B')->update(['cover' => $this->old.'hilang.jpg']);
        $before = Unduh::all()->toArray();

        $this->artisan('unduh:move-to-r2 --execute')->assertFailed();

        expect(Unduh::all()->toArray())->toBe($before)->and(Storage::disk('r2')->allFiles())->toBe([]);
    });

    it('refuses the r2.dev address', function () {
        config(['filesystems.disks.r2.url' => 'https://pub-x.r2.dev']);
        $this->artisan('unduh:move-to-r2 --execute')->assertFailed();

        expect(Storage::disk('r2')->allFiles())->toBe([]);
    });
});
