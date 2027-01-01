<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Unduh;
use App\Support\R2;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class UnduhController extends Controller
{
    public function index()
    {
        $categories = Category::whereNull('parent_id')
            ->where('type', 'unduh')
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        foreach ($categories as $category) {
            // Get unduh items for this category
            $category->unduh_items = Unduh::where('unduh_category_id', $category->id)
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            // Get child categories
            $category->children = Category::where('parent_id', $category->id)
                ->where('type', 'unduh')
                ->orderBy('seq')
                ->orderBy('id')
                ->get();

            // Get unduh items for each child category
            foreach ($category->children as $child) {
                $child->unduh_items = Unduh::where('unduh_category_id', $child->id)
                    ->orderBy('seq')
                    ->orderBy('id')
                    ->get();
            }
        }

        return Inertia::render('Unduh/Index', [
            'categories' => $categories,
        ]);
    }

    public function storeCategory(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'required|integer|min:1',
            'parent_id' => 'nullable|exists:category,id',
        ]);

        $targetPosition = $validated['seq'];
        $parentId = $validated['parent_id'] ?? null;

        DB::transaction(function () use ($validated, $targetPosition, $parentId) {
            // Load all categories in the same level ordered by seq
            $query = Category::where('type', 'unduh');

            if ($parentId) {
                $query->where('parent_id', $parentId);
            } else {
                $query->whereNull('parent_id');
            }

            $allItems = $query->orderBy('seq')->lockForUpdate()->get();
            $totalCount = $allItems->count();

            // If inserting at a position other than last, shift items
            if ($targetPosition <= $totalCount) {
                $targetSeq = $allItems[$targetPosition - 1]->seq;

                // Shift items down (increment seq)
                $query = Category::where('type', 'unduh');
                if ($parentId) {
                    $query->where('parent_id', $parentId);
                } else {
                    $query->whereNull('parent_id');
                }
                $query->where('seq', '>=', $targetSeq)->increment('seq');

                $newSeq = $targetSeq;
            } else {
                // Inserting at last position
                $newSeq = $totalCount > 0 ? $allItems->last()->seq + 1 : 1;
            }

            Category::create([
                'title' => $validated['title'],
                'seq' => $newSeq,
                'parent_id' => $parentId,
                'type' => 'unduh',
            ]);
        });

        return back()->with('success', 'Kategori berhasil ditambahkan');
    }

    public function updateCategory(Request $request, Category $category)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'seq' => 'required|integer|min:1',
            'parent_id' => 'nullable|exists:category,id',
        ]);

        // Handle reordering with shift-based algorithm
        if (isset($validated['seq'])) {
            $targetPosition = $validated['seq'];

            DB::transaction(function () use ($targetPosition, $category) {
                // Load all categories in the same level ordered by seq, id
                $query = Category::where('type', 'unduh');

                if ($category->parent_id) {
                    $query->where('parent_id', $category->parent_id);
                } else {
                    $query->whereNull('parent_id');
                }

                $allItems = $query->orderBy('seq')->orderBy('id')->lockForUpdate()->get();

                // Find current position
                $currentIndex = $allItems->search(fn ($item) => $item->id == $category->id);
                if ($currentIndex === false) {
                    return;
                }

                $currentPosition = $currentIndex + 1;
                $totalCount = $allItems->count();

                // Validate target position
                if ($targetPosition > $totalCount) {
                    $targetPosition = $totalCount;
                }

                // No-op if position unchanged
                if ($targetPosition === $currentPosition) {
                    return;
                }

                $movingItem = $allItems[$currentIndex];
                $targetItem = $allItems[$targetPosition - 1];

                if ($targetPosition > $currentPosition) {
                    // Moving DOWN
                    $targetSeq = $targetItem->seq;

                    // Check if we need to handle duplicate seq values
                    if ($movingItem->seq == $targetSeq) {
                        // Items have same seq, just swap their seq values
                        $movingItem->seq = $targetSeq + 1;
                    } else {
                        // Normal case: shift items up (decrement seq)
                        if ($movingItem->seq + 1 <= $targetSeq) {
                            $query = Category::where('type', 'unduh');
                            if ($category->parent_id) {
                                $query->where('parent_id', $category->parent_id);
                            } else {
                                $query->whereNull('parent_id');
                            }
                            $query->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])->decrement('seq');
                        }
                        $movingItem->seq = $targetSeq;
                    }
                } else {
                    // Moving UP
                    $targetSeq = $targetItem->seq;

                    // Check if we need to handle duplicate seq values
                    if ($movingItem->seq == $targetSeq) {
                        // Items have same seq, decrement moving item's seq
                        $movingItem->seq = $targetSeq - 1;
                    } else {
                        // Normal case: shift items down (increment seq)
                        if ($targetSeq <= $movingItem->seq - 1) {
                            $query = Category::where('type', 'unduh');
                            if ($category->parent_id) {
                                $query->where('parent_id', $category->parent_id);
                            } else {
                                $query->whereNull('parent_id');
                            }
                            $query->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])->increment('seq');
                        }
                        $movingItem->seq = $targetSeq;
                    }
                }

                $movingItem->save();
            });

            unset($validated['seq']);
        }

        $category->update([
            'title' => $validated['title'],
            'parent_id' => $validated['parent_id'] ?? null,
        ]);

        return back()->with('success', 'Kategori berhasil diupdate');
    }

    public function destroyCategory(Category $category)
    {
        $category->delete();

        return back()->with('success', 'Kategori berhasil dihapus');
    }

    public function store(Request $request)
    {
        $validated = $this->validateUnduh($request);
        $files = $this->uploadFiles($request);
        $coverPath = $files['cover'] ?? null;
        $urlPath = $files['url'] ?? null;
        $isPdf = $this->isPdf($urlPath, $validated['link_url'] ?? null);

        $targetPosition = $validated['seq'];
        $categoryId = $validated['unduh_category_id'];

        try {
            DB::transaction(function () use ($validated, $targetPosition, $categoryId, $coverPath, $urlPath, $isPdf) {
                // Load all items in the same category ordered by seq
                $allItems = Unduh::where('unduh_category_id', $categoryId)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                $totalCount = $allItems->count();

                // If inserting at a position other than last, shift items
                if ($targetPosition <= $totalCount) {
                    $targetSeq = $allItems[$targetPosition - 1]->seq;

                    // Shift items down (increment seq)
                    Unduh::where('unduh_category_id', $categoryId)
                        ->where('seq', '>=', $targetSeq)
                        ->increment('seq');

                    $newSeq = $targetSeq;
                } else {
                    // Inserting at last position
                    $newSeq = $totalCount > 0 ? $allItems->last()->seq + 1 : 1;
                }

                Unduh::create([
                    'unduh_category_id' => $categoryId,
                    'title' => $validated['title'],
                    'is_pdf' => $isPdf,
                    'cover' => $coverPath,
                    'url' => $urlPath,
                    'link_url' => $validated['link_url'] ?? null,
                    'seq' => $newSeq,
                ]);
            });
        } catch (Throwable $e) {
            $this->deleteFiles($files);

            throw $e;
        }

        return back()->with('success', 'Unduh berhasil ditambahkan');
    }

    public function update(Request $request, Unduh $unduh)
    {
        $validated = $this->validateUnduh($request);
        $files = $this->uploadFiles($request);
        $replaced = array_intersect_key(['cover' => $unduh->cover, 'url' => $unduh->url], $files);
        $coverPath = $files['cover'] ?? $unduh->cover;
        $urlPath = $files['url'] ?? $unduh->url;
        $isPdf = $this->isPdf($urlPath, $validated['link_url'] ?? null);

        try {
            // Handle reordering with shift-based algorithm
            if (isset($validated['seq'])) {
                $targetPosition = $validated['seq']; // Visual position from frontend

                DB::transaction(function () use ($targetPosition, $unduh) {
                    // Step 1: Load all items in the same category ordered by seq, id
                    $allItems = Unduh::where('unduh_category_id', $unduh->unduh_category_id)
                        ->orderBy('seq')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    // Step 2: Find current position
                    $currentIndex = $allItems->search(fn ($item) => $item->id == $unduh->id);
                    if ($currentIndex === false) {
                        return;
                    }

                    $currentPosition = $currentIndex + 1;
                    $totalCount = $allItems->count();

                    // Step 3: Validate target position
                    if ($targetPosition > $totalCount) {
                        $targetPosition = $totalCount;
                    }

                    // Step 4: No-op if position unchanged
                    if ($targetPosition === $currentPosition) {
                        return;
                    }

                    $movingItem = $allItems[$currentIndex];
                    $targetItem = $allItems[$targetPosition - 1];

                    if ($targetPosition > $currentPosition) {
                        // Moving DOWN
                        $targetSeq = $targetItem->seq;

                        // Check if we need to handle duplicate seq values
                        if ($movingItem->seq == $targetSeq) {
                            // Items have same seq, just swap their seq values
                            $movingItem->seq = $targetSeq + 1;
                        } else {
                            // Normal case: shift items up (decrement seq)
                            if ($movingItem->seq + 1 <= $targetSeq) {
                                Unduh::where('unduh_category_id', $unduh->unduh_category_id)
                                    ->whereBetween('seq', [$movingItem->seq + 1, $targetSeq])
                                    ->decrement('seq');
                            }
                            $movingItem->seq = $targetSeq;
                        }
                    } else {
                        // Moving UP
                        $targetSeq = $targetItem->seq;

                        // Check if we need to handle duplicate seq values
                        if ($movingItem->seq == $targetSeq) {
                            // Items have same seq, decrement moving item's seq
                            $movingItem->seq = $targetSeq - 1;
                        } else {
                            // Normal case: shift items down (increment seq)
                            if ($targetSeq <= $movingItem->seq - 1) {
                                Unduh::where('unduh_category_id', $unduh->unduh_category_id)
                                    ->whereBetween('seq', [$targetSeq, $movingItem->seq - 1])
                                    ->increment('seq');
                            }
                            $movingItem->seq = $targetSeq;
                        }
                    }

                    $movingItem->save();
                });

                unset($validated['seq']);
            }

            $unduh->update([
                'unduh_category_id' => $validated['unduh_category_id'],
                'title' => $validated['title'],
                'is_pdf' => $isPdf,
                'cover' => $coverPath,
                'url' => $urlPath,
                'link_url' => $validated['link_url'] ?? null,
            ]);
        } catch (Throwable $e) {
            $this->deleteFiles($files);

            throw $e;
        }

        // Only now, so a failed save never leaves the item without its old files.
        $this->deleteFiles($replaced);

        return back()->with('success', 'Unduh berhasil diupdate');
    }

    public function destroy(Unduh $unduh)
    {
        $unduh->delete();
        $this->deleteFiles([$unduh->cover, $unduh->url]);

        return back()->with('success', 'Unduh berhasil dihapus');
    }

    private function validateUnduh(Request $request): array
    {
        return $request->validate([
            'unduh_category_id' => 'required|exists:category,id',
            'title' => 'required|string',
            // Very large pixel counts run PHP out of memory while decoding, whatever the file size.
            'cover' => ['bail', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360', 'dimensions:max_width=12000,max_height=12000'],
            'url' => 'bail|nullable|file|mimes:pdf|max:51200',
            'link_url' => 'nullable|string',
            'seq' => 'required|integer|min:1',
        ], [
            'cover.uploaded' => 'Gambar gagal terkirim. Ukurannya mungkin melebihi batas server.',
            'cover.mimes' => 'Format gambar harus JPG, PNG, atau WebP.',
            'cover.max' => 'Ukuran gambar maksimal 15 MB.',
            'cover.dimensions' => 'Gambar tidak bisa dibaca atau lebih dari 12000 piksel.',
            'url.uploaded' => 'PDF gagal terkirim. Ukurannya mungkin melebihi batas server. Pakai Link URL untuk file besar.',
            'url.mimes' => 'File harus PDF.',
            'url.max' => 'Ukuran PDF maksimal 50 MB. Pakai Link URL untuk file yang lebih besar.',
        ]);
    }

    /**
     * Upload the files sent with the form to R2.
     *
     * @return array{cover?: string, url?: string} public URL per form field
     */
    private function uploadFiles(Request $request): array
    {
        $files = array_filter(['cover' => $request->file('cover'), 'url' => $request->file('url')]);

        if ($files !== [] && ! R2::isConfigured()) {
            throw ValidationException::withMessages([array_key_first($files) => 'Penyimpanan file (Cloudflare R2) belum diatur di server. Hubungi admin teknis.']);
        }

        $uploaded = [];

        foreach ($files as $field => $file) {
            $path = 'unduh/'.Str::uuid().($field === 'cover' ? '.webp' : '.pdf');

            try {
                $contents = $field === 'cover' ? R2::toWebp($file, $field)[0] : fopen($file->getPathname(), 'r');
                // Listed before the upload, so a file that arrived despite an error is cleaned up too.
                $uploaded[$field] = Storage::disk(R2::DISK)->url($path);
                R2::put($path, $contents, $field === 'cover' ? 'image/webp' : 'application/pdf');
            } catch (Throwable $e) {
                $this->deleteFiles($uploaded);

                if ($e instanceof ValidationException) {
                    throw $e;
                }

                report($e);

                throw ValidationException::withMessages([$field => 'File gagal disimpan. Coba lagi, atau hubungi admin teknis kalau tetap gagal.']);
            }
        }

        return $uploaded;
    }

    /**
     * Delete files by their URL. Items from before R2 have theirs in public/assets/upload/unduh.
     *
     * @param  iterable<string|null>  $urls
     */
    private function deleteFiles(iterable $urls): void
    {
        foreach ($urls as $url) {
            // Two items can share one file.
            if (Unduh::where('cover', $url)->orWhere('url', $url)->exists()) {
                continue;
            }

            $path = (string) parse_url((string) $url, PHP_URL_PATH);

            if (preg_match('~/(unduh/[0-9a-f-]{36}\.[a-z0-9]+)$~', $path, $match)) {
                R2::delete([$match[1]]);
            } elseif (str_contains($path, 'assets/upload/unduh/')) {
                $file = public_path('assets/upload/unduh/'.basename($path));

                if (is_file($file) && ! @unlink($file)) {
                    Log::warning('Unduh file not deleted', ['path' => $file]);
                }
            }
        }
    }

    private function isPdf(?string $url, ?string $linkUrl): bool
    {
        return str_ends_with(strtolower((string) $url), '.pdf') || str_ends_with(strtolower((string) $linkUrl), '.pdf');
    }
}
