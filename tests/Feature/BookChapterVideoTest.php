<?php

use App\Models\BookChapter;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('video_category', function (Blueprint $table) {
        $table->id();
        $table->string('title');
    });
    Schema::create('book_chapters', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->unsignedInteger('video_category_id')->nullable();
        $table->string('youtube_url')->nullable();
    });

    DB::table('video_category')->insert(['id' => 5, 'title' => 'Ceramah Hong Kong']);
    DB::table('book_chapters')->insert(['id' => 1, 'title' => 'Bab 1']);

    $this->chapter = BookChapter::find(1);
    $this->link = fn (): array => $this->chapter->fresh()->only(['video_category_id', 'youtube_url']);

    $this->actingAs(User::factory()->create());
});

it('replaces a video link with a YouTube link and back', function () {
    $this->put('/book/chapter/1/video', ['video_category_id' => 5, 'youtube_url' => null])->assertSessionHasNoErrors();
    expect(($this->link)())->toBe(['video_category_id' => 5, 'youtube_url' => null]);

    $this->put('/book/chapter/1/video', ['video_category_id' => null, 'youtube_url' => 'https://youtu.be/GeP905oAQ1A'])->assertSessionHasNoErrors();
    expect(($this->link)())->toBe(['video_category_id' => null, 'youtube_url' => 'https://youtu.be/GeP905oAQ1A']);

    $this->put('/book/chapter/1/video', ['video_category_id' => 5, 'youtube_url' => null])->assertSessionHasNoErrors();
    expect(($this->link)())->toBe(['video_category_id' => 5, 'youtube_url' => null]);
});

it('clears both links', function (array $current) {
    $this->chapter->update($current);

    $this->put('/book/chapter/1/video', ['video_category_id' => null, 'youtube_url' => null])->assertSessionHasNoErrors();

    expect(($this->link)())->toBe(['video_category_id' => null, 'youtube_url' => null]);
})->with([
    'video' => [['video_category_id' => 5]],
    'youtube' => [['youtube_url' => 'https://youtu.be/GeP905oAQ1A']],
]);

it('stores a blank link as null', function () {
    $this->put('/book/chapter/1/video', ['youtube_url' => '   '])->assertSessionHasNoErrors();

    expect(($this->link)()['youtube_url'])->toBeNull();
});

it('accepts links to a single video', function (string $url) {
    $this->put('/book/chapter/1/video', ['youtube_url' => $url])->assertSessionHasNoErrors();

    expect(($this->link)()['youtube_url'])->toBe($url);
})->with([
    'https://youtu.be/GeP905oAQ1A?t=90',
    'https://www.youtube.com/watch?v=Hj3fOmkbzq0',
    'https://m.youtube.com/watch?feature=share&v=2AWA_o6GFiI&t=3',
    'https://youtube.com/shorts/xOnSFJNLjig',
    'https://www.youtube.com/live/xOnSFJNLjig',
    'https://www.youtube-nocookie.com/embed/xOnSFJNLjig',
]);

it('rejects links that are not a single YouTube video', function (string $url) {
    $this->chapter->update(['video_category_id' => 5]);

    $this->put('/book/chapter/1/video', ['youtube_url' => $url])
        ->assertSessionHasErrors(['youtube_url' => 'Link YouTube tidak valid. Contoh: https://youtu.be/GeP905oAQ1A']);

    expect(($this->link)())->toBe(['video_category_id' => 5, 'youtube_url' => null]);
})->with([
    'https://example.com',
    'https://www.youtube.com/playlist?list=PLrAXtmErZgOeiKm4sgNOknGvNjby9efdf',
    'https://www.youtube.com/@masterlu',
    'https://youtu.be/GeP905oAQ1Axx',
    'javascript:alert("https://youtu.be/GeP905oAQ1A")',
]);

it('rejects both links at once', function () {
    $this->put('/book/chapter/1/video', ['video_category_id' => 5, 'youtube_url' => 'https://youtu.be/GeP905oAQ1A'])
        ->assertSessionHasErrors(['video_category_id' => 'Pilih salah satu: Link ke Video atau Link YouTube.']);

    expect(($this->link)())->toBe(['video_category_id' => null, 'youtube_url' => null]);
});
