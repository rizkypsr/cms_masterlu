<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // These tables come from the legacy MySQL dump, not migrations.
    Schema::create('category', function (Blueprint $table) {
        $table->id();
        $table->integer('parent_id')->nullable();
        $table->string('title')->nullable();
        $table->string('type')->nullable();
        $table->string('languange')->nullable();
        $table->integer('seq')->default(0);
    });
    Schema::create('video_category', function (Blueprint $table) {
        $table->id();
        $table->integer('parent_id')->nullable();
        $table->integer('sub_category_id')->nullable();
        $table->string('title')->nullable();
        $table->integer('seq')->default(0);
    });
    $this->actingAs(User::factory()->create());
});

it('counts items and empty chapters on the Topik 3 list', function () {
    Schema::create('topics3', function (Blueprint $table) {
        $table->id();
        $table->integer('book_category_id')->nullable();
        $table->string('title');
        $table->integer('seq')->default(0);
    });
    Schema::create('topics3_chapters', function (Blueprint $table) {
        $table->id();
        $table->integer('parent_id')->nullable();
        $table->integer('topics3_id');
        $table->integer('seq')->default(0);
        $table->integer('have_child')->default(0);
        $table->integer('video_category_id')->nullable();
    });
    Schema::create('topics3_contents', function (Blueprint $table) {
        $table->id();
        $table->integer('topics3_chapters_id');
    });
    DB::table('topics3')->insert([['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B']]);
    foreach ([[1, null, 1, 1], [2, 1, 1, 0], [3, 1, 1, 0], [4, 99, 1, 0], [5, null, 2, 0]] as [$id, $parent, $owner, $group]) {
        DB::table('topics3_chapters')->insert(['id' => $id, 'parent_id' => $parent, 'topics3_id' => $owner, 'have_child' => $group]);
    }
    DB::table('topics3_contents')->insert([['topics3_chapters_id' => 2], ['topics3_chapters_id' => 2], ['topics3_chapters_id' => 5]]);

    $this->get('/topic3/1')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('contentCounts', fn ($counts) => $counts->all() == [2 => 2])
        ->where('emptyCounts', fn ($counts) => $counts->all() == [1 => 1]));
});

it('shows which video categories have a video, a subtitle and sub-videos', function (string $lang, string $url) {
    Schema::create('video', function (Blueprint $table) {
        $table->id();
        $table->integer('parent_id')->nullable();
        $table->integer('video_category_id')->nullable();
        $table->integer('video_sub_group_id')->nullable();
        $table->string('url')->nullable();
    });
    Schema::create('video_sub_group', function (Blueprint $table) {
        $table->id();
        $table->integer('video_id');
    });
    Schema::create('video_subtitle', function (Blueprint $table) {
        $table->id();
        $table->integer('video_id');
    });
    DB::table('category')->insert(['id' => 1, 'type' => 'video', 'languange' => $lang]);
    DB::table('category')->insert(['id' => 2, 'parent_id' => 1, 'type' => 'video', 'languange' => $lang]);
    // 11 is complete, 12 has a video without a link, 13 has nothing, 14 lost its parent.
    foreach ([[10, null], [11, 10], [12, 10], [13, 10], [14, 99]] as [$id, $parent]) {
        DB::table('video_category')->insert(['id' => $id, 'parent_id' => $parent, 'sub_category_id' => 2]);
    }
    DB::table('video')->insert([
        ['id' => 1, 'parent_id' => null, 'video_category_id' => 11, 'video_sub_group_id' => null, 'url' => 'https://youtu.be/a'],
        ['id' => 2, 'parent_id' => 1, 'video_category_id' => null, 'video_sub_group_id' => 1, 'url' => 'https://youtu.be/b'],
        ['id' => 3, 'parent_id' => null, 'video_category_id' => 12, 'video_sub_group_id' => null, 'url' => ''],
    ]);
    DB::table('video_sub_group')->insert(['id' => 1, 'video_id' => 1]);
    DB::table('video_subtitle')->insert([['video_id' => 1], ['video_id' => 1]]);

    $empty = ['video' => false, 'subtitle' => false, 'subVideos' => 0];
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('videoStatuses.11', ['video' => true, 'subtitle' => true, 'subVideos' => 1])
        ->where('videoStatuses.12', $empty)
        ->where('videoStatuses.13', $empty)
        ->where('emptyCounts', fn ($counts) => $counts->all() == [2 => 2]));
})->with([
    ['CH', '/video/daftar-isi/2'],
    ['ID', '/video/topik/2'],
]);
