<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Video;
use App\Models\VideoCategory;
use App\Models\VideoSubGroup;
use App\Models\VideoSubtitle;
use Done\Subtitles\Subtitles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class VideoCategoryController extends Controller
{
    public function daftarIsi(?Category $category = null)
    {
        $categories = Category::whereNull('parent_id')
            ->where('type', 'video')
            ->where('languange', 'CH')
            ->with(['children' => function ($query) {
                $query->where('languange', 'CH')->orderBy('seq')->orderBy('id');
            }])
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        // If a category is selected, load video categories
        $videoCategories = [];
        $selectedCategory = null;
        $videoCategoryStoreUrl = null;

        if ($category) {
            $category->load('parent');
            $selectedCategory = $category;

            $videoCategories = VideoCategory::where('sub_category_id', $category->id)
                ->whereNull('parent_id')
                ->with(['children' => function ($query) {
                    $query->orderBy('seq')->orderBy('id');
                }])
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            $videoCategoryStoreUrl = "/video/daftar-isi/category/{$category->id}/video-category";
        }

        return Inertia::render('Video/Index', [
            'categories' => $categories,
            'lang' => 'CH',
            'storeUrl' => '/video/daftar-isi/category',
            'videoCategories' => $videoCategories,
            'selectedCategory' => $selectedCategory,
            'videoCategoryStoreUrl' => $videoCategoryStoreUrl,
            ...$this->videoStatus($category),
        ]);
    }

    public function topik(?Category $category = null)
    {
        $categories = Category::whereNull('parent_id')
            ->where('type', 'video')
            ->where('languange', 'ID')
            ->with(['children' => function ($query) {
                $query->where('languange', 'ID')->orderBy('seq')->orderBy('id');
            }])
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        // If a category is selected, load video categories
        $videoCategories = [];
        $selectedCategory = null;
        $videoCategoryStoreUrl = null;

        if ($category) {
            $category->load('parent');
            $selectedCategory = $category;

            $videoCategories = VideoCategory::where('sub_category_id', $category->id)
                ->whereNull('parent_id')
                ->with(['children' => function ($query) {
                    $query->orderBy('seq')->orderBy('id');
                }])
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            $videoCategoryStoreUrl = "/video/topik/category/{$category->id}/video-category";
        }

        return Inertia::render('Video/Index', [
            'categories' => $categories,
            'lang' => 'ID',
            'storeUrl' => '/video/topik/category',
            'videoCategories' => $videoCategories,
            'selectedCategory' => $selectedCategory,
            'videoCategoryStoreUrl' => $videoCategoryStoreUrl,
            ...$this->videoStatus($category),
        ]);
    }

    /**
     * What the video categories of the selected list have, and how many still lack a video per list.
     */
    private function videoStatus(?Category $category): array
    {
        $linked = fn ($query) => $query->whereNull('parent_id')->where('url', '!=', '');
        $subVideoCounts = $category ? DB::table('video as sub')
            ->join('video_sub_group as sub_group', 'sub_group.id', '=', 'sub.video_sub_group_id')
            ->join('video as main', 'main.id', '=', 'sub_group.video_id')
            ->join('video_category', 'video_category.id', '=', 'main.video_category_id')
            ->where('video_category.sub_category_id', $category->id)
            ->groupBy('main.video_category_id')
            ->selectRaw('main.video_category_id, count(*) as total')
            ->pluck('total', 'main.video_category_id') : [];

        return [
            'videoStatuses' => VideoCategory::whereNotNull('parent_id')
                ->where('sub_category_id', $category?->id)
                ->withExists([
                    'videos as has_video' => $linked,
                    'videos as has_subtitle' => fn ($query) => $query->whereNull('parent_id')->has('subtitles'),
                ])
                ->get()
                ->mapWithKeys(fn (VideoCategory $item) => [$item->id => [
                    'video' => (bool) $item->has_video,
                    'subtitle' => (bool) $item->has_subtitle,
                    'subVideos' => $subVideoCounts[$item->id] ?? 0,
                ]]),
            'emptyCounts' => VideoCategory::whereHas('parent')
                ->whereDoesntHave('videos', $linked)
                ->groupBy('sub_category_id')->selectRaw('sub_category_id, count(*) as total')->pluck('total', 'sub_category_id'),
        ];
    }

    public function showVideoCategory(Request $request, VideoCategory $videoCategory)
    {
        // Load parent relationship
        $videoCategory->load('parent');

        // Get main video for this video_category
        $video = Video::where('video_category_id', $videoCategory->id)
            ->whereNull('parent_id')
            ->withCount('subtitles')
            ->first();

        // Get sub-videos: video_sub_group items for this video, with their video children
        $subVideos = [];
        if ($video) {
            $subVideos = VideoSubGroup::where('video_id', $video->id)
                ->with(['videos' => function ($query) {
                    $query->withCount('subtitles')->orderBy('seq')->orderBy('id');
                }])
                ->orderBy('seq')
                ->orderBy('id')
                ->get();
        }

        // The dialog on the list page loads the same data without leaving the page.
        if ($request->wantsJson()) {
            return response()->json(['video' => $video, 'subVideos' => $subVideos]);
        }

        // Get the category to determine language
        $category = Category::find($videoCategory->sub_category_id);
        $lang = $category?->languange ?? 'CH';

        return Inertia::render('Video/Detail', [
            'video' => $video,
            'videoCategory' => $videoCategory,
            'subVideos' => $subVideos,
            'lang' => $lang,
        ]);
    }

    public function storeDaftarIsi(Request $request)
    {
        return $this->store($request, 'CH');
    }

    public function storeTopik(Request $request)
    {
        return $this->store($request, 'ID');
    }

    private function store(Request $request, string $lang)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'parent_id' => 'nullable|exists:category,id',
            'seq' => 'nullable|integer',
        ]);

        $position = $request->seq;

        $categories = Category::where('parent_id', $request->parent_id)
            ->where('type', 'video')
            ->where('languange', $lang)
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        $totalCategories = $categories->count();

        foreach ($categories as $index => $cat) {
            $cat->update(['seq' => $index + 1]);
        }

        if (! $position || $position > $totalCategories) {
            $newSeq = $totalCategories + 1;
        } else {
            Category::where('parent_id', $request->parent_id)
                ->where('type', 'video')
                ->where('languange', $lang)
                ->where('seq', '>=', $position)
                ->increment('seq');

            $newSeq = $position;
        }

        Category::create([
            'title' => $request->title,
            'parent_id' => $request->parent_id,
            'seq' => $newSeq,
            'type' => 'video',
            'languange' => $lang,
        ]);

        return back();
    }

    public function update(Request $request, Category $category)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $data = ['title' => $request->title];
        $lang = $category->languange;

        // Always update the title first
        $category->update(['title' => $request->title]);

        if (isset($request->seq)) {
            $targetPosition = $request->seq;

            DB::transaction(function () use ($category, $targetPosition, $lang) {
                $allItems = Category::where('parent_id', $category->parent_id)
                    ->where('type', 'video')
                    ->where('languange', $lang)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $allItems->search(fn ($c) => $c->id === $category->id);
                if ($currentIndex === false) {
                    return;
                }

                $currentPosition = $currentIndex + 1;
                $totalCount = $allItems->count();

                if ($targetPosition > $totalCount) {
                    $targetPosition = $totalCount;
                }

                if ($targetPosition === $currentPosition) {
                    return;
                }

                $movingItem = $allItems[$currentIndex];

                if ($targetPosition > $currentPosition) {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Category::where('parent_id', $category->parent_id)
                        ->where('type', 'video')
                        ->where('languange', $lang)
                        ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                        ->decrement('seq');

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Category::where('parent_id', $category->parent_id)
                        ->where('type', 'video')
                        ->where('languange', $lang)
                        ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                        ->increment('seq');

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });
        }

        return back();
    }

    public function destroy(Category $category)
    {
        // Get all video categories in this category
        $videoCategories = VideoCategory::where('category_id', $category->id)->get();

        foreach ($videoCategories as $videoCategory) {
            // Get all videos in this video category
            $videos = Video::where('video_category_id', $videoCategory->id)->get();

            foreach ($videos as $video) {
                // Delete all subtitles for this video
                VideoSubtitle::where('video_id', $video->id)->delete();

                // Get all sub groups for this video
                $subGroups = VideoSubGroup::where('video_id', $video->id)->get();

                foreach ($subGroups as $subGroup) {
                    // Delete all child videos in this sub group
                    Video::where('video_sub_group_id', $subGroup->id)->delete();
                }

                // Delete all sub groups for this video
                VideoSubGroup::where('video_id', $video->id)->delete();

                // Delete child videos (parent_id relationship)
                Video::where('parent_id', $video->id)->delete();

                // Delete the video
                $video->delete();
            }

            // Delete the video category
            $videoCategory->delete();
        }

        // Delete the category
        $category->delete();

        return back();
    }

    // Video Category CRUD
    public function storeVideoCategory(Request $request, Category $category)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
            'parent_id' => 'nullable|exists:video_category,id',
        ]);

        $position = $request->seq;
        $parentId = $request->parent_id;

        // Determine category_id (top-level parent) and sub_category_id (selected category)
        $categoryId = $category->parent_id ?? $category->id;
        $subCategoryId = $category->id;

        // If parent_id is set, we're adding a child, otherwise a root video category
        if ($parentId) {
            $videoCategories = VideoCategory::where('parent_id', $parentId)
                ->orderBy('seq')
                ->orderBy('id')
                ->get();
        } else {
            $videoCategories = VideoCategory::where('sub_category_id', $category->id)
                ->whereNull('parent_id')
                ->orderBy('seq')
                ->orderBy('id')
                ->get();
        }

        $total = $videoCategories->count();

        foreach ($videoCategories as $index => $vc) {
            $vc->update(['seq' => $index + 1]);
        }

        if (! $position || $position > $total) {
            $newSeq = $total + 1;
        } else {
            if ($parentId) {
                VideoCategory::where('parent_id', $parentId)
                    ->where('seq', '>=', $position)
                    ->increment('seq');
            } else {
                VideoCategory::where('sub_category_id', $category->id)
                    ->whereNull('parent_id')
                    ->where('seq', '>=', $position)
                    ->increment('seq');
            }

            $newSeq = $position;
        }

        VideoCategory::create([
            'title' => $request->title,
            'category_id' => $categoryId,
            'sub_category_id' => $subCategoryId,
            'parent_id' => $parentId,
            'seq' => $newSeq,
        ]);

        return back();
    }

    public function updateVideoCategory(Request $request, VideoCategory $videoCategory)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $data = ['title' => $request->title];

        // Always update the title first
        $videoCategory->update(['title' => $request->title]);

        if (isset($request->seq)) {
            $targetPosition = $request->seq;
            $isChild = $videoCategory->parent_id !== null;

            DB::transaction(function () use ($videoCategory, $targetPosition, $isChild) {
                if ($isChild) {
                    $allItems = VideoCategory::where('parent_id', $videoCategory->parent_id)
                        ->orderBy('seq')
                        ->lockForUpdate()
                        ->get();
                } else {
                    $allItems = VideoCategory::where('sub_category_id', $videoCategory->sub_category_id)
                        ->whereNull('parent_id')
                        ->orderBy('seq')
                        ->lockForUpdate()
                        ->get();
                }

                $currentIndex = $allItems->search(fn ($vc) => $vc->id === $videoCategory->id);
                if ($currentIndex === false) {
                    return;
                }

                $currentPosition = $currentIndex + 1;
                $totalCount = $allItems->count();

                if ($targetPosition > $totalCount) {
                    $targetPosition = $totalCount;
                }

                if ($targetPosition === $currentPosition) {
                    return;
                }

                $movingItem = $allItems[$currentIndex];

                if ($targetPosition > $currentPosition) {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    if ($isChild) {
                        VideoCategory::where('parent_id', $videoCategory->parent_id)
                            ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                            ->decrement('seq');
                    } else {
                        VideoCategory::where('sub_category_id', $videoCategory->sub_category_id)
                            ->whereNull('parent_id')
                            ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                            ->decrement('seq');
                    }

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    if ($isChild) {
                        VideoCategory::where('parent_id', $videoCategory->parent_id)
                            ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                            ->increment('seq');
                    } else {
                        VideoCategory::where('sub_category_id', $videoCategory->sub_category_id)
                            ->whereNull('parent_id')
                            ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                            ->increment('seq');
                    }

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });
        }

        return back();
    }

    public function destroyVideoCategory(VideoCategory $videoCategory)
    {
        // Get all videos in this video category
        $videos = Video::where('video_category_id', $videoCategory->id)->get();

        foreach ($videos as $video) {
            // Delete all subtitles for this video
            VideoSubtitle::where('video_id', $video->id)->delete();

            // Get all sub groups for this video
            $subGroups = VideoSubGroup::where('video_id', $video->id)->get();

            foreach ($subGroups as $subGroup) {
                // Delete all child videos in this sub group
                Video::where('video_sub_group_id', $subGroup->id)->delete();
            }

            // Delete all sub groups for this video
            VideoSubGroup::where('video_id', $video->id)->delete();

            // Delete child videos (parent_id relationship)
            Video::where('parent_id', $video->id)->delete();

            // Delete the video
            $video->delete();
        }

        // Delete the video category
        $videoCategory->delete();

        return back();
    }

    // Video CRUD
    public function storeVideo(Request $request, Category $category)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'video_category_id' => 'required|exists:video_category,id',
            'seq' => 'nullable|integer',
        ]);

        $position = $request->seq;
        $videoCategoryId = $request->video_category_id;

        $videos = Video::where('video_category_id', $videoCategoryId)
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        $total = $videos->count();

        foreach ($videos as $index => $v) {
            $v->update(['seq' => $index + 1]);
        }

        if (! $position || $position > $total) {
            $newSeq = $total + 1;
        } else {
            Video::where('video_category_id', $videoCategoryId)
                ->where('seq', '>=', $position)
                ->increment('seq');

            $newSeq = $position;
        }

        Video::create([
            'title' => $request->title,
            'video_category_id' => $videoCategoryId,
            'seq' => $newSeq,
        ]);

        return back();
    }

    public function updateVideo(Request $request, Video $video)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'synopsis' => 'nullable|string',
            'url' => 'nullable|string',
            'url_audio' => 'nullable|string',
            'seq' => 'nullable|integer',
        ]);

        $data = [
            'title' => $request->title,
            'synopsis' => $request->synopsis,
            'url' => $request->url,
            'url_audio' => $request->url_audio,
        ];

        if ($request->has('seq')) {
            $newPosition = $request->seq;

            $videos = Video::where('video_category_id', $video->video_category_id)
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            $currentPosition = $videos->search(fn ($v) => $v->id === $video->id) + 1;

            if ($newPosition !== $currentPosition) {
                foreach ($videos as $index => $v) {
                    if ($v->id !== $video->id) {
                        $v->update(['seq' => $index + 1]);
                    }
                }

                $videos = Video::where('video_category_id', $video->video_category_id)
                    ->where('id', '!=', $video->id)
                    ->orderBy('seq')
                    ->orderBy('id')
                    ->get();

                $total = $videos->count();

                if ($newPosition > $total + 1) {
                    $newPosition = $total + 1;
                }

                Video::where('video_category_id', $video->video_category_id)
                    ->where('id', '!=', $video->id)
                    ->where('seq', '>=', $newPosition)
                    ->increment('seq');

                $data['seq'] = $newPosition;
            }
        }

        $video->update($data);

        return back();
    }

    public function destroyVideo(Video $video)
    {
        // Delete all subtitles for this video
        VideoSubtitle::where('video_id', $video->id)->delete();

        // Get all sub groups for this video
        $subGroups = VideoSubGroup::where('video_id', $video->id)->get();

        foreach ($subGroups as $subGroup) {
            // Delete all child videos in this sub group
            Video::where('video_sub_group_id', $subGroup->id)->delete();
        }

        // Delete all sub groups for this video
        VideoSubGroup::where('video_id', $video->id)->delete();

        // Delete child videos (parent_id relationship)
        Video::where('parent_id', $video->id)->delete();

        // Delete the video
        $video->delete();

        return back();
    }

    // Video Detail Page - Create/Update Video
    public function storeOrUpdateVideoDetail(Request $request, VideoCategory $videoCategory)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'synopsis' => 'nullable|string',
            'url' => 'nullable|string',
            'url_audio' => 'nullable|string',
        ]);

        Video::updateOrCreate(
            ['video_category_id' => $videoCategory->id],
            [
                'title' => $request->title,
                'synopsis' => $request->synopsis,
                'url' => $request->url,
                'url_audio' => $request->url_audio,
            ]
        );

        return back();
    }

    // Sub-Video CRUD (video_sub_group and video items in detail page)
    public function storeSubVideo(Request $request, VideoCategory $videoCategory)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'synopsis' => 'nullable|string',
            'url' => 'nullable|string',
            'url_audio' => 'nullable|string',
            'seq' => 'nullable|integer',
            'group_id' => 'nullable|exists:video_sub_group,id',
            'new_group_name' => 'nullable|string|max:255',
        ]);

        // Get main video for this video_category
        $mainVideo = Video::where('video_category_id', $videoCategory->id)
            ->whereNull('parent_id')
            ->first();

        // If no main video exists, create one
        if (! $mainVideo) {
            $mainVideo = Video::create([
                'video_category_id' => $videoCategory->id,
                'title' => $videoCategory->title,
            ]);
        }

        $position = $request->seq;
        $groupId = $request->group_id;
        $newGroupName = $request->new_group_name;

        // If creating a new group
        if (! $groupId && $newGroupName) {
            // Create new video_sub_group
            $subGroups = VideoSubGroup::where('video_id', $mainVideo->id)
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            $total = $subGroups->count();
            $newGroupSeq = $total + 1;

            $newGroup = VideoSubGroup::create([
                'name' => $newGroupName,
                'video_id' => $mainVideo->id,
                'seq' => $newGroupSeq,
            ]);

            $groupId = $newGroup->id;
        }

        if ($groupId) {
            // Adding a video child to a sub-group
            $videos = Video::where('video_sub_group_id', $groupId)
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            $total = $videos->count();

            foreach ($videos as $index => $v) {
                $v->update(['seq' => $index + 1]);
            }

            if (! $position || $position > $total) {
                $newSeq = $total + 1;
            } else {
                Video::where('video_sub_group_id', $groupId)
                    ->where('seq', '>=', $position)
                    ->increment('seq');

                $newSeq = $position;
            }

            Video::create([
                'title' => $request->title,
                'synopsis' => $request->synopsis,
                'url' => $request->url,
                'url_audio' => $request->url_audio,
                'video_sub_group_id' => $groupId,
                'parent_id' => $mainVideo->id,
                'seq' => $newSeq,
            ]);
        }

        return back();
    }

    public function updateSubVideo(Request $request, VideoSubGroup $subVideo)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $data = ['name' => $request->title];

        if (isset($request->seq)) {
            $targetPosition = $request->seq;

            DB::transaction(function () use ($subVideo, $targetPosition) {
                $allItems = VideoSubGroup::where('video_id', $subVideo->video_id)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $allItems->search(fn ($sg) => $sg->id === $subVideo->id);
                if ($currentIndex === false) {
                    return;
                }

                $currentPosition = $currentIndex + 1;
                $totalCount = $allItems->count();

                if ($targetPosition > $totalCount) {
                    $targetPosition = $totalCount;
                }

                if ($targetPosition === $currentPosition) {
                    return;
                }

                $movingItem = $allItems[$currentIndex];

                if ($targetPosition > $currentPosition) {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    VideoSubGroup::where('video_id', $subVideo->video_id)
                        ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                        ->decrement('seq');

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    VideoSubGroup::where('video_id', $subVideo->video_id)
                        ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                        ->increment('seq');

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });
        } else {
            $subVideo->update($data);
        }

        return back();
    }

    public function destroySubVideo(VideoSubGroup $subVideo)
    {
        // Delete all child videos in this sub group
        Video::where('video_sub_group_id', $subVideo->id)->delete();

        // Delete the sub video group
        $subVideo->delete();

        return back();
    }

    // Sub-Video Child (Video) CRUD
    public function updateSubVideoChild(Request $request, Video $video)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'synopsis' => 'nullable|string',
            'url' => 'nullable|string',
            'url_audio' => 'nullable|string',
            'seq' => 'nullable|integer',
        ]);

        $data = [
            'title' => $request->title,
            'synopsis' => $request->synopsis,
            'url' => $request->url,
            'url_audio' => $request->url_audio,
        ];

        if (isset($request->seq)) {
            $targetPosition = $request->seq;

            DB::transaction(function () use ($video, $targetPosition) {
                $allItems = Video::where('video_sub_group_id', $video->video_sub_group_id)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $allItems->search(fn ($v) => $v->id === $video->id);
                if ($currentIndex === false) {
                    return;
                }

                $currentPosition = $currentIndex + 1;
                $totalCount = $allItems->count();

                if ($targetPosition > $totalCount) {
                    $targetPosition = $totalCount;
                }

                if ($targetPosition === $currentPosition) {
                    return;
                }

                $movingItem = $allItems[$currentIndex];

                if ($targetPosition > $currentPosition) {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Video::where('video_sub_group_id', $video->video_sub_group_id)
                        ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                        ->decrement('seq');

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Video::where('video_sub_group_id', $video->video_sub_group_id)
                        ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                        ->increment('seq');

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });
        }

        $video->update($data);

        return back();
    }

    public function destroySubVideoChild(Video $video)
    {
        $video->delete();

        return back();
    }

    // Subtitle CRUD
    public function showSubtitle(Video $video)
    {
        $subtitles = VideoSubtitle::where('video_id', $video->id)
            ->orderBy('timestamp')
            ->get();

        return Inertia::render('Video/Subtitle', [
            'video' => $video,
            'subtitles' => $subtitles,
        ]);
    }

    public function storeSubtitle(Request $request, Video $video)
    {
        $request->validate([
            'timestamp' => 'required|string|max:20',
            'description' => 'required|string',
        ]);

        // Convert timestamp string (HH:MM:SS or MM:SS) to seconds
        $timeParts = explode(':', $request->timestamp);
        $seconds = 0;

        if (count($timeParts) === 3) {
            // HH:MM:SS format
            $seconds = ((int) $timeParts[0] * 3600 + (int) $timeParts[1] * 60 + (int) $timeParts[2]);
        } elseif (count($timeParts) === 2) {
            // MM:SS format
            $seconds = ((int) $timeParts[0] * 60 + (int) $timeParts[1]);
        } else {
            // Assume it's already in seconds
            $seconds = (int) $request->timestamp;
        }

        VideoSubtitle::create([
            'video_id' => $video->id,
            'timestamp' => $seconds,
            'description' => $request->description,
        ]);

        return back();
    }

    public function uploadSrtFile(Request $request, Video $video)
    {
        $request->validate([
            'srt_file' => 'required|file|mimes:srt,txt|max:10240', // Max 10MB
        ]);

        try {
            $file = $request->file('srt_file');

            if (! $file) {
                return back()->withErrors(['error' => 'No file uploaded']);
            }

            $content = file_get_contents($file->getRealPath());

            if (empty($content)) {
                return back()->withErrors(['error' => 'File is empty']);
            }

            // Parse SRT file using mantas-done/subtitles
            $subtitles = (new Subtitles)->loadFromString($content);

            // Convert to internal format and save
            $internalFormat = $subtitles->getInternalFormat();

            if (empty($internalFormat)) {
                return back()->withErrors(['error' => 'No subtitles found in file']);
            }

            $count = 0;
            foreach ($internalFormat as $subtitle) {
                // Store timestamp as seconds (consistent with manual entry)
                $timestamp = (int) $subtitle['start'];

                // Get subtitle text (join lines if multiple)
                $description = is_array($subtitle['lines'])
                    ? implode("\n", $subtitle['lines'])
                    : $subtitle['lines'];

                VideoSubtitle::create([
                    'video_id' => $video->id,
                    'timestamp' => $timestamp,
                    'description' => $description,
                ]);

                $count++;
            }

            return back()->with('success', "SRT file uploaded successfully! {$count} subtitles added.");
        } catch (\Exception $e) {
            return back()->withErrors(['error' => 'Failed to parse SRT file: '.$e->getMessage()]);
        }
    }

    public function exportSrtFile(Video $video)
    {
        $subtitles = VideoSubtitle::where('video_id', $video->id)
            ->orderBy('timestamp')
            ->get();

        if ($subtitles->isEmpty()) {
            return back()->withErrors(['error' => 'No subtitles to export']);
        }

        // Normalize to milliseconds for SRT format.
        // New data is stored as seconds; old SRT uploads stored as milliseconds.
        // Values >= 86400 are old ms data (no subtitle realistically >= 24h in seconds).
        $startMsList = $subtitles
            ->map(fn ($subtitle) => $subtitle->timestamp >= 86400 ? $subtitle->timestamp : $subtitle->timestamp * 1000)
            ->values();

        $fallbackDurationMs = 2000;
        $srtContent = '';
        $index = 1;

        foreach ($subtitles as $position => $subtitle) {
            $startMs = $startMsList[$position];
            $nextStartMs = $startMsList[$position + 1] ?? null;

            // End time = start of next subtitle (rolling caption style).
            // For the last subtitle there is no next start, so fall back to a default duration.
            $endMs = $nextStartMs ?? $startMs + $fallbackDurationMs;

            $startTime = $this->formatSrtTimestamp($startMs);
            $endTime = $this->formatSrtTimestamp($endMs);

            // Strip HTML tags from description for SRT export
            $text = trim(strip_tags($subtitle->description));

            $srtContent .= "{$index}\n";
            $srtContent .= "{$startTime} --> {$endTime}\n";
            $srtContent .= "{$text}\n\n";

            $index++;
        }

        $filename = 'video_'.$video->id.'_subtitles.srt';

        return response($srtContent, 200)
            ->header('Content-Type', 'text/plain')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    /**
     * Format a millisecond value into the SRT timestamp format HH:MM:SS,mmm.
     */
    private function formatSrtTimestamp(int $milliseconds): string
    {
        $milliseconds = max(0, $milliseconds);

        $totalSeconds = intdiv($milliseconds, 1000);
        $ms = $milliseconds % 1000;
        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $secs = $totalSeconds % 60;

        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $secs, $ms);
    }

    public function updateSubtitle(Request $request, VideoSubtitle $subtitle)
    {
        $request->validate([
            'timestamp' => 'required|string|max:20',
            'description' => 'required|string',
        ]);

        // Convert timestamp string (HH:MM:SS or MM:SS) to seconds
        $timeParts = explode(':', $request->timestamp);
        $seconds = 0;

        if (count($timeParts) === 3) {
            // HH:MM:SS format
            $seconds = ((int) $timeParts[0] * 3600 + (int) $timeParts[1] * 60 + (int) $timeParts[2]);
        } elseif (count($timeParts) === 2) {
            // MM:SS format
            $seconds = ((int) $timeParts[0] * 60 + (int) $timeParts[1]);
        } else {
            // Assume it's already in seconds
            $seconds = (int) $request->timestamp;
        }

        $subtitle->update([
            'timestamp' => $seconds,
            'description' => $request->description,
        ]);

        return back();
    }

    public function destroySubtitle(VideoSubtitle $subtitle)
    {
        $subtitle->delete();

        return back();
    }

    public function destroyAllSubtitles(Video $video)
    {
        VideoSubtitle::where('video_id', $video->id)->delete();

        return back();
    }
}
