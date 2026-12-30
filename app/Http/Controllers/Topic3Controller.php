<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Topic3;
use App\Models\Topic3Chapter;
use App\Models\Topic3Content;
use App\Models\Topic3ContentCategory;
use App\Models\VideoCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class Topic3Controller extends Controller
{
    public function index($topic3 = null)
    {
        // If topic3 is a string/int (ID), fetch the model
        if ($topic3 && ! ($topic3 instanceof Topic3)) {
            $topic3 = Topic3::find($topic3);
        }

        $categories = Category::whereNull('parent_id')
            ->where('type', 'topic3')
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        // Load topics3 for each category
        foreach ($categories as $cat) {
            $cat->topics3 = Topic3::where('book_category_id', $cat->id)
                ->orderBy('seq')
                ->get();
        }

        $chapters = [];
        $selectedTopic3 = null;

        if ($topic3) {
            $topic3->load('bookCategory');
            $selectedTopic3 = $topic3;

            $chapters = Topic3Chapter::where('topics3_id', $topic3->id)
                ->whereNull('parent_id')
                ->with(['children' => function ($query) {
                    $query->with(['children' => function ($q) {
                        $q->with('videoCategory')->orderBy('seq');
                    }, 'videoCategory'])->orderBy('seq');
                }, 'videoCategory'])
                ->orderBy('seq')
                ->get();
        }

        // Get video categories for modal
        $videoCategories = VideoCategory::whereNotNull('parent_id')
            ->orderBy('parent_id')
            ->orderBy('seq')
            ->get();

        return Inertia::render('Topic3/Index', [
            'categories' => $categories,
            'storeUrl' => '/topic3/category',
            'chapters' => $chapters,
            'selectedTopic3' => $selectedTopic3,
            'videoCategories' => $videoCategories,
            'contentCounts' => Topic3Content::whereIn('topics3_chapters_id', $topic3 ? Topic3Chapter::where('topics3_id', $topic3->id)->pluck('id') : [])
                ->groupBy('topics3_chapters_id')->selectRaw('topics3_chapters_id, count(*) as total')->pluck('total', 'topics3_chapters_id'),
            // Chapters whose parent was deleted never show on the list, so they are not counted.
            'emptyCounts' => Topic3Chapter::where('have_child', 0)
                ->where(fn ($query) => $query->whereNull('parent_id')
                    ->orWhereHas('parent', fn ($parent) => $parent->whereNull('parent_id')->orWhereHas('parent')))
                ->whereNotIn('id', Topic3Content::whereNotNull('topics3_chapters_id')->select('topics3_chapters_id'))
                ->groupBy('topics3_id')->selectRaw('topics3_id, count(*) as total')->pluck('total', 'topics3_id'),
        ]);
    }

    public function showContent(Request $request, Topic3Chapter $chapter)
    {
        $chapter->load(['topic3', 'parent']);

        $contents = Topic3Content::where('topics3_chapters_id', $chapter->id)
            ->with('category')
            ->orderBy('page')
            ->get();

        // Get all content categories for dropdown
        $contentCategories = Topic3ContentCategory::orderBy('seq')->orderBy('name')->get();

        // The dialog on the list page loads the same data without leaving the page.
        if ($request->wantsJson()) {
            return response()->json(['contents' => $contents, 'contentCategories' => $contentCategories]);
        }

        return Inertia::render('Topic3/Content', [
            'chapter' => $chapter,
            'contents' => $contents,
            'contentCategories' => $contentCategories,
        ]);
    }

    // Category CRUD
    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'parent_id' => 'nullable|exists:category,id',
            'seq' => 'nullable|integer',
        ]);

        $position = $request->seq;

        $categories = Category::where('parent_id', $request->parent_id)
            ->where('type', 'topic3')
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
                ->where('type', 'topic3')
                ->where('seq', '>=', $position)
                ->increment('seq');

            $newSeq = $position;
        }

        Category::create([
            'title' => $request->title,
            'parent_id' => $request->parent_id,
            'seq' => $newSeq,
            'type' => 'topic3',
        ]);

        return back();
    }

    public function update(Request $request, Category $category)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $validated = $request->only(['title', 'seq']);

        if (isset($validated['seq'])) {
            $targetPosition = $validated['seq'];

            DB::transaction(function () use ($targetPosition, $category) {
                $allItems = Category::where('parent_id', $category->parent_id)
                    ->where('type', 'topic3')
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $allItems->search(fn ($item) => $item->id == $category->id);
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
                        ->where('type', 'topic3')
                        ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                        ->decrement('seq');

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Category::where('parent_id', $category->parent_id)
                        ->where('type', 'topic3')
                        ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                        ->increment('seq');

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });

            unset($validated['seq']);
        }

        $category->fill($validated);
        $category->save();

        return back();
    }

    public function destroy(Category $category)
    {
        // Get all topic3 in this category
        $topics3 = Topic3::where('book_category_id', $category->id)->get();

        foreach ($topics3 as $topic3) {
            // Get all chapters for this topic3
            $chapters = Topic3Chapter::where('topics3_id', $topic3->id)->get();

            foreach ($chapters as $chapter) {
                // Delete all contents for this chapter
                Topic3Content::where('topics3_chapters_id', $chapter->id)->delete();
            }

            // Delete all chapters for this topic3
            Topic3Chapter::where('topics3_id', $topic3->id)->delete();

            // Delete the topic3
            $topic3->delete();
        }

        // Delete the category
        $category->delete();

        return back();
    }

    // Topic3 CRUD (without file uploads)
    public function storeTopic3(Request $request, Category $category)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $position = $request->seq;

        $topics3 = Topic3::where('book_category_id', $category->id)
            ->orderBy('seq')
            ->get();

        $total = $topics3->count();

        foreach ($topics3 as $index => $topic3) {
            $topic3->update(['seq' => $index + 1]);
        }

        if (! $position || $position > $total) {
            $newSeq = $total + 1;
        } else {
            Topic3::where('book_category_id', $category->id)
                ->where('seq', '>=', $position)
                ->increment('seq');

            $newSeq = $position;
        }

        Topic3::create([
            'title' => $request->title,
            'book_category_id' => $category->id,
            'seq' => $newSeq,
        ]);

        return back();
    }

    public function updateTopic3(Request $request, Topic3 $topic3)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $validated = $request->only(['title', 'seq']);

        if (isset($validated['seq'])) {
            $targetPosition = $validated['seq'];

            DB::transaction(function () use ($targetPosition, $topic3) {
                $allItems = Topic3::where('book_category_id', $topic3->book_category_id)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $allItems->search(fn ($item) => $item->id == $topic3->id);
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

                    Topic3::where('book_category_id', $topic3->book_category_id)
                        ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                        ->decrement('seq');

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    Topic3::where('book_category_id', $topic3->book_category_id)
                        ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                        ->increment('seq');

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });

            unset($validated['seq']);
        }

        $topic3->fill($validated);
        $topic3->save();

        return back();
    }

    public function destroyTopic3(Topic3 $topic3)
    {
        // Get all chapters for this topic3
        $chapters = Topic3Chapter::where('topics3_id', $topic3->id)->get();

        foreach ($chapters as $chapter) {
            // Delete all contents for this chapter
            Topic3Content::where('topics3_chapters_id', $chapter->id)->delete();
        }

        // Delete all chapters for this topic3
        Topic3Chapter::where('topics3_id', $topic3->id)->delete();

        // Delete the topic3
        $topic3->delete();

        return back();
    }

    // Chapter CRUD
    public function storeChapter(Request $request, Topic3 $topic3)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
            'parent_id' => 'nullable|exists:topics3_chapters,id',
            'have_child' => 'required|integer',
        ]);

        $position = $request->seq;
        $parentId = $request->parent_id;

        if ($parentId) {
            $chapters = Topic3Chapter::where('parent_id', $parentId)
                ->orderBy('seq')
                ->get();
        } else {
            $chapters = Topic3Chapter::where('topics3_id', $topic3->id)
                ->whereNull('parent_id')
                ->orderBy('seq')
                ->get();
        }

        $total = $chapters->count();

        foreach ($chapters as $index => $chapter) {
            $chapter->update(['seq' => $index + 1]);
        }

        if (! $position || $position > $total) {
            $newSeq = $total + 1;
        } else {
            if ($parentId) {
                Topic3Chapter::where('parent_id', $parentId)
                    ->where('seq', '>=', $position)
                    ->increment('seq');
            } else {
                Topic3Chapter::where('topics3_id', $topic3->id)
                    ->whereNull('parent_id')
                    ->where('seq', '>=', $position)
                    ->increment('seq');
            }

            $newSeq = $position;
        }

        Topic3Chapter::create([
            'title' => $request->title,
            'topics3_id' => $topic3->id,
            'parent_id' => $parentId,
            'seq' => $newSeq,
            'have_child' => $request->have_child,
        ]);

        return back();
    }

    public function updateChapter(Request $request, Topic3Chapter $chapter)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'nullable|integer',
        ]);

        $validated = $request->only(['title', 'seq']);

        if (isset($validated['seq'])) {
            $targetPosition = $validated['seq'];

            DB::transaction(function () use ($targetPosition, $chapter) {
                if ($chapter->parent_id) {
                    $allItems = Topic3Chapter::where('parent_id', $chapter->parent_id)
                        ->orderBy('seq')
                        ->lockForUpdate()
                        ->get();
                } else {
                    $allItems = Topic3Chapter::where('topics3_id', $chapter->topics3_id)
                        ->whereNull('parent_id')
                        ->orderBy('seq')
                        ->lockForUpdate()
                        ->get();
                }

                $currentIndex = $allItems->search(fn ($item) => $item->id == $chapter->id);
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

                    if ($chapter->parent_id) {
                        Topic3Chapter::where('parent_id', $chapter->parent_id)
                            ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                            ->decrement('seq');
                    } else {
                        Topic3Chapter::where('topics3_id', $chapter->topics3_id)
                            ->whereNull('parent_id')
                            ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                            ->decrement('seq');
                    }

                    $movingItem->seq = $targetSeq;
                } else {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    if ($chapter->parent_id) {
                        Topic3Chapter::where('parent_id', $chapter->parent_id)
                            ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                            ->increment('seq');
                    } else {
                        Topic3Chapter::where('topics3_id', $chapter->topics3_id)
                            ->whereNull('parent_id')
                            ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                            ->increment('seq');
                    }

                    $movingItem->seq = $targetSeq;
                }

                $movingItem->save();
            });

            unset($validated['seq']);
        }

        $chapter->fill($validated);
        $chapter->save();

        return back();
    }

    public function destroyChapter(Topic3Chapter $chapter)
    {
        // Delete all contents for this chapter
        Topic3Content::where('topics3_chapters_id', $chapter->id)->delete();

        // Delete the chapter
        $chapter->delete();

        return back();
    }

    // Content CRUD (with category support)
    public function storeContent(Request $request, Topic3Chapter $chapter)
    {
        $request->validate([
            'page' => 'required|integer',
            'content' => 'required|string',
            'category_id' => 'nullable|exists:topics3_content_category,id',
            'new_category_name' => 'nullable|string|max:255',
        ]);

        $categoryId = $request->category_id;

        // If new category name is provided, create it
        if ($request->new_category_name) {
            $maxSeq = Topic3ContentCategory::max('seq') ?? 0;
            $newCategory = Topic3ContentCategory::create([
                'name' => $request->new_category_name,
                'seq' => $maxSeq + 1,
            ]);
            $categoryId = $newCategory->id;
        }

        // Check if page number already exists
        $existingContent = Topic3Content::where('topics3_chapters_id', $chapter->id)
            ->where('page', $request->page)
            ->first();

        if ($existingContent) {
            // Find the highest page number
            $maxPage = Topic3Content::where('topics3_chapters_id', $chapter->id)
                ->max('page') ?? 0;

            // Move existing content to next available page
            $existingContent->update(['page' => $maxPage + 1]);
        }

        Topic3Content::create([
            'topics3_chapters_id' => $chapter->id,
            'category_id' => $categoryId,
            'page' => $request->page,
            'content' => $request->content,
        ]);

        return back();
    }

    /**
     * Store many contents at once from a single text block split on numbered lines ("1.", "2.", ...).
     */
    public function bulkStoreContent(Request $request, Topic3Chapter $chapter)
    {
        $request->validate([
            'text' => 'required|string',
            'category_id' => 'nullable|exists:topics3_content_category,id',
            'new_category_name' => 'nullable|string|max:255',
        ]);

        $items = self::splitNumberedText($request->text);

        if ($items === []) {
            return back()->withErrors(['text' => 'Tidak ada data bernomor yang ditemukan (contoh: "1." di baris sendiri).']);
        }

        $categoryId = $request->category_id;

        if ($request->new_category_name) {
            $maxSeq = Topic3ContentCategory::max('seq') ?? 0;
            $categoryId = Topic3ContentCategory::create([
                'name' => $request->new_category_name,
                'seq' => $maxSeq + 1,
            ])->id;
        }

        $page = (Topic3Content::where('topics3_chapters_id', $chapter->id)->max('page') ?? 0) + 1;

        DB::transaction(function () use ($items, $chapter, $categoryId, &$page) {
            foreach ($items as $item) {
                Topic3Content::create([
                    'topics3_chapters_id' => $chapter->id,
                    'category_id' => $categoryId,
                    'page' => $page++,
                    'content' => self::plainTextToHtml($item),
                ]);
            }
        });

        return back();
    }

    /**
     * Split text into numbered blocks. A block starts at either:
     * - a line that is only "N." (always), or
     * - a line "N. text" when N is the next number in sequence and the line above is blank,
     *   so numbered lists inside an answer are not split.
     * The number line is kept as part of its block. Text before the first number is ignored.
     *
     * @return list<string>
     */
    public static function splitNumberedText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $blocks = [];
        $current = null;
        $lastNumber = null;
        $previousBlank = true;

        foreach ($lines as $line) {
            $startsBlock = false;

            if (preg_match('/^\s*(\d+)\.\s*$/u', $line, $match)) {
                $startsBlock = true;
            } elseif (preg_match('/^\s*(\d+)\.\s+\S/u', $line, $match)) {
                $startsBlock = $previousBlank
                    && ($lastNumber === null || (int) $match[1] === $lastNumber + 1);
            }

            if ($startsBlock) {
                if ($current !== null) {
                    $blocks[] = $current;
                }
                $current = [trim($line)];
                $lastNumber = (int) $match[1];
            } elseif ($current !== null) {
                $current[] = rtrim($line);
            }

            $previousBlank = trim($line) === '';
        }

        if ($current !== null) {
            $blocks[] = $current;
        }

        return array_map(fn (array $block) => trim(implode("\n", $block)), $blocks);
    }

    /**
     * Convert plain text into editor HTML as one paragraph with a <br> per line break,
     * so blank lines between "Tanya" and "Master" are kept exactly as typed.
     */
    public static function plainTextToHtml(string $text): string
    {
        $lines = array_map(fn (string $line) => e(rtrim($line)), explode("\n", $text));

        return '<p>'.implode('<br>', $lines).'</p>';
    }

    public function updateContent(Request $request, Topic3Content $content)
    {
        $request->validate([
            'page' => 'required|integer',
            'content' => 'required|string',
            'category_id' => 'nullable|exists:topics3_content_category,id',
            'new_category_name' => 'nullable|string|max:255',
        ]);

        $categoryId = $request->category_id;

        // If new category name is provided, create it
        if ($request->new_category_name) {
            $maxSeq = Topic3ContentCategory::max('seq') ?? 0;
            $newCategory = Topic3ContentCategory::create([
                'name' => $request->new_category_name,
                'seq' => $maxSeq + 1,
            ]);
            $categoryId = $newCategory->id;
        }

        // Check if the new page number is different and already exists
        if ($request->page !== $content->page) {
            $existingContent = Topic3Content::where('topics3_chapters_id', $content->topics3_chapters_id)
                ->where('page', $request->page)
                ->where('id', '!=', $content->id)
                ->first();

            if ($existingContent) {
                // Swap page numbers
                $oldPage = $content->page;
                $newPage = $request->page;

                // Temporarily set to a high number to avoid unique constraint issues
                $tempPage = Topic3Content::where('topics3_chapters_id', $content->topics3_chapters_id)
                    ->max('page') + 1000;

                $content->update(['page' => $tempPage]);
                $existingContent->update(['page' => $oldPage]);
                $content->update(['page' => $newPage]);
            } else {
                $content->update(['page' => $request->page]);
            }
        }

        $content->update([
            'content' => $request->content,
            'category_id' => $categoryId,
        ]);

        return back();
    }

    public function destroyContent(Topic3Content $content)
    {
        $content->delete();

        return back();
    }

    public function bulkDeleteContent(Request $request)
    {
        $request->validate([
            'content_ids' => 'required|array',
            'content_ids.*' => 'exists:topics3_contents,id',
        ]);

        Topic3Content::whereIn('id', $request->content_ids)->delete();

        return back();
    }

    // Content Category CRUD
    public function storeContentCategory(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'seq' => 'nullable|integer',
        ]);

        $maxSeq = Topic3ContentCategory::max('seq') ?? 0;

        Topic3ContentCategory::create([
            'name' => $request->name,
            'description' => $request->description,
            'seq' => $request->seq ?? ($maxSeq + 1),
        ]);

        return back();
    }

    public function updateContentCategory(Request $request, Topic3ContentCategory $category)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'seq' => 'nullable|integer',
        ]);

        $category->update($request->only(['name', 'description', 'seq']));

        return back();
    }

    public function destroyContentCategory(Topic3ContentCategory $category)
    {
        // Check if category is being used
        $usageCount = Topic3Content::where('category_id', $category->id)->count();

        if ($usageCount > 0) {
            return back()->withErrors(['error' => "Cannot delete category. It is being used by {$usageCount} content(s)."]);
        }

        $category->delete();

        return back();
    }

    // Bulk assign category to multiple contents
    public function bulkAssignCategory(Request $request)
    {
        $request->validate([
            'content_ids' => 'required|array',
            'content_ids.*' => 'exists:topics3_contents,id',
            'category_id' => 'nullable|exists:topics3_content_category,id',
            'new_category_name' => 'nullable|string|max:255',
        ]);

        $categoryId = $request->category_id;

        // If new category name is provided, create it
        if ($request->new_category_name) {
            $maxSeq = Topic3ContentCategory::max('seq') ?? 0;
            $newCategory = Topic3ContentCategory::create([
                'name' => $request->new_category_name,
                'seq' => $maxSeq + 1,
            ]);
            $categoryId = $newCategory->id;
        }

        // Update all selected contents
        Topic3Content::whereIn('id', $request->content_ids)
            ->whereNull('category_id') // Only update contents without category
            ->update(['category_id' => $categoryId]);

        return back()->with('success', 'Kategori berhasil ditambahkan ke konten terpilih');
    }

    // Get available video categories for modal
    public function getVideoCategories()
    {
        $videoCategories = VideoCategory::whereNotNull('parent_id')
            ->orderBy('parent_id')
            ->orderBy('seq')
            ->get();

        return response()->json($videoCategories);
    }

    // Update chapter's video category
    public function updateChapterVideo(Request $request, Topic3Chapter $chapter)
    {
        $request->validate([
            'video_category_id' => 'nullable|exists:video_category,id',
        ]);

        $chapter->update([
            'video_category_id' => $request->video_category_id,
        ]);

        return back();
    }
}
