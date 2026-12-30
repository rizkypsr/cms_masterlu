<script setup lang="ts">
import { Icon } from '@iconify/vue';
import { Head, usePage, useForm, router } from '@inertiajs/vue3';
import { ref, computed, onMounted } from 'vue';
import ChapterActions from '@/components/ChapterActions.vue';
import ChapterContentDialog from '@/components/ChapterContentDialog.vue';
import ChapterImagesDialog from '@/components/ChapterImagesDialog.vue';
import ChapterStatus from '@/components/ChapterStatus.vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useReloadOnReturn } from '@/composables/useReloadOnReturn';
import DashboardLayout from '@/layouts/DashboardLayout.vue';
import { cn } from '@/lib/utils';

interface Category {
    id: number;
    title: string;
    seq: number;
    parent_id: number | null;
    parent?: Category | null;
    topics2?: Topic2[];
}

interface Topic2 {
    id: number;
    title: string;
    seq: number;
    book_category_id?: number;
}

interface Topic2Chapter {
    id: number;
    title: string;
    seq: number;
    have_child: number;
    parent_id: number | null;
    video_category_id?: number | null;
    children?: Topic2Chapter[];
}

const props = defineProps<{
    categories: Category[];
    storeUrl: string;
    chapters?: Topic2Chapter[];
    selectedTopic2?: Topic2 | null;
    videoCategories: any[];
    /** Pages and pictures per chapter id; chapters without any are left out. */
    contentCounts: Record<number, number>;
    imageCounts: Record<number, number>;
    /** Chapters without any page per topic 2 id; complete ones are left out. */
    emptyCounts: Record<number, number>;
}>();

useReloadOnReturn(['contentCounts', 'imageCounts', 'emptyCounts']);

const onlyEmpty = ref(false);
const emptyCount = computed(() => props.emptyCounts[props.selectedTopic2?.id ?? 0] ?? 0);

/** Hides rows instead of filtering the list, because the chapter forms read positions from the full list. */
const isShown = (chapter: Topic2Chapter): boolean =>
    !onlyEmpty.value || (chapter.have_child === 0 ? !props.contentCounts[chapter.id] : !!chapter.children?.some(isShown));

const page = usePage();
const user = page.props.auth?.user;

// Modal states
const modalOpen = ref(false);
const modalType = ref<'view' | 'add' | 'edit' | 'delete'>('view');
const modalTitle = ref('');
const selectedItem = ref<Category | null>(null);
const modalContext = ref<'category' | 'topic2' | 'chapter'>('category');

// Topic2 modal states
const selectedTopic2ForModal = ref<Topic2 | null>(null);

// Chapter modal states
const selectedChapter = ref<Topic2Chapter | null>(null);
const selectedChapterParent = ref<Topic2Chapter | null>(null);

// Combobox state
const comboboxOpen = ref(false);

// Form
const form = useForm({
    title: '',
    parent_id: null as number | null,
    seq: null as number | null,
});

// Topic2 form (without file fields)
const topic2Form = useForm({
    title: '',
    seq: null as number | null,
});

// Chapter form
const chapterForm = useForm({
    title: '',
    seq: null as number | null,
    have_child: 1 as number,
    parent_id: null as number | null,
});

// Urutan options for categories
const urutanOptions = computed(() => {
    const options: { position: number; label: string }[] = [];
    
    // Helper function to truncate text
    const truncateText = (text: string, maxLength: number = 50) => {
        if (text.length <= maxLength) return text;
        return text.substring(0, maxLength) + '...';
    };
    
    if (modalContext.value === 'topic2') {
        // For topic2 modal, use the category's topics2
        const items = selectedItem.value?.topics2 || [];
        
        items.forEach((topic2, index) => {
            const position = index + 1;
            options.push({
                position,
                label: `${position} - ${truncateText(topic2.title)}`,
            });
        });
        
        const lastPosition = items.length + 1;
        options.push({
            position: lastPosition,
            label: `${lastPosition} - (Terakhir)`,
        });
    } else if (modalContext.value === 'chapter') {
        // For chapter modal
        let items: Topic2Chapter[] = [];
        
        if (selectedChapterParent.value) {
            // Adding/editing child chapter
            items = selectedChapterParent.value.children || [];
        } else {
            // Adding/editing parent chapter
            items = props.chapters || [];
        }
        
        items.forEach((chapter, index) => {
            const position = index + 1;
            options.push({
                position,
                label: `${position} - ${truncateText(chapter.title)}`,
            });
        });
        
        const lastPosition = items.length + 1;
        options.push({
            position: lastPosition,
            label: `${lastPosition} - (Terakhir)`,
        });
    } else {
        // For category modal
        const items = props.categories;
        
        items.forEach((cat, index) => {
            const position = index + 1;
            options.push({
                position,
                label: `${position} - ${truncateText(cat.title)}`,
            });
        });
        
        const lastPosition = items.length + 1;
        options.push({
            position: lastPosition,
            label: `${lastPosition} - (Terakhir)`,
        });
    }
    
    return options;
});

const selectedUrutanLabel = computed(() => {
    let seq: number | null = null;
    if (modalContext.value === 'topic2') {
        seq = topic2Form.seq;
    } else if (modalContext.value === 'chapter') {
        seq = chapterForm.seq;
    } else {
        seq = form.seq;
    }
    const option = urutanOptions.value.find(opt => opt.position === seq);
    return option?.label || 'Pilih urutan...';
});

const selectUrutan = (position: number) => {
    if (modalContext.value === 'topic2') {
        topic2Form.seq = position;
    } else if (modalContext.value === 'chapter') {
        chapterForm.seq = position;
    } else {
        form.seq = position;
    }
    comboboxOpen.value = false;
};

// Category modal functions
const openModal = (type: 'view' | 'add' | 'edit' | 'delete', item?: Category) => {
    modalContext.value = 'category';
    modalType.value = type;
    selectedItem.value = item || null;

    switch (type) {
        case 'view':
            modalTitle.value = 'Lihat Detail';
            break;
        case 'add':
            modalTitle.value = 'Tambah Kategori';
            form.reset();
            form.parent_id = null;
            form.seq = props.categories.length + 1;
            break;
        case 'edit':
            modalTitle.value = 'Edit';
            form.title = item?.title || '';
            const currentPosition = props.categories.findIndex(c => c.id === item?.id) + 1;
            form.seq = currentPosition || null;
            break;
        case 'delete':
            modalTitle.value = 'Hapus';
            break;
    }

    modalOpen.value = true;
};

const handleSubmit = () => {
    if (modalType.value === 'add') {
        form.post(props.storeUrl, {
            onSuccess: () => {
                modalOpen.value = false;
                form.reset();
            },
        });
    } else if (modalType.value === 'edit' && selectedItem.value) {
        form.put(`/topic2/category/${selectedItem.value.id}`, {
            onSuccess: () => {
                modalOpen.value = false;
                form.reset();
            },
        });
    }
};

const handleDelete = () => {
    if (selectedItem.value) {
        router.delete(`/topic2/category/${selectedItem.value.id}`, {
            onSuccess: () => {
                modalOpen.value = false;
            },
        });
    }
};

// Topic2 modal functions
const openTopic2Modal = (type: 'add' | 'edit' | 'delete', topic2?: Topic2, category?: Category) => {
    modalContext.value = 'topic2';
    modalType.value = type;
    selectedTopic2ForModal.value = topic2 || null;
    
    if (type === 'add') {
        modalTitle.value = 'Form Topik 2';
        topic2Form.reset();
        topic2Form.seq = (category?.topics2?.length || 0) + 1;
        selectedItem.value = category || null; // Store category for submission
    } else if (type === 'edit') {
        modalTitle.value = 'Edit Topik 2';
        topic2Form.title = topic2!.title;
        // Find which category this topic2 belongs to
        const parentCategory = props.categories.find(c => c.topics2?.some(t => t.id === topic2!.id));
        const pos = (parentCategory?.topics2?.findIndex(t => t.id === topic2!.id) ?? -1) + 1;
        topic2Form.seq = pos || null;
    } else if (type === 'delete') {
        modalTitle.value = 'Hapus';
    }
    
    modalOpen.value = true;
};

const handleTopic2Submit = () => {
    const categoryId = selectedItem.value?.id; // Use selectedItem which stores the category
    if (!categoryId && modalType.value === 'add') return;
    
    if (modalType.value === 'add') {
        topic2Form.post(`/topic2/category/${categoryId}/topic2`, {
            onSuccess: () => {
                modalOpen.value = false;
                topic2Form.reset();
            },
        });
    } else if (modalType.value === 'edit' && selectedTopic2ForModal.value) {
        topic2Form.put(`/topic2/${selectedTopic2ForModal.value.id}`, {
            onSuccess: () => {
                modalOpen.value = false;
                topic2Form.reset();
            },
        });
    }
};

const handleTopic2Delete = () => {
    if (selectedTopic2ForModal.value) {
        router.delete(`/topic2/${selectedTopic2ForModal.value.id}`, {
            onSuccess: () => modalOpen.value = false,
        });
    }
};


// Chapter modal functions
const openChapterModal = (type: 'add' | 'edit' | 'delete', formType?: 'group' | 'noChild', chapter?: Topic2Chapter, parent?: Topic2Chapter) => {
    modalContext.value = 'chapter';
    modalType.value = type;
    selectedChapter.value = chapter || null;
    selectedChapterParent.value = parent || null;
    
    if (type === 'add') {
        if (formType === 'group') {
            if (parent) {
                // Green button on parent chapter: Add child chapter that CAN have children
                modalTitle.value = 'Form Chapter (with children)';
                chapterForm.reset();
                chapterForm.parent_id = parent.id;
                chapterForm.seq = (parent.children?.length || 0) + 1;
                chapterForm.have_child = 1; // Can have children
            } else {
                // Green button on header: Add root chapter that CAN have children
                modalTitle.value = 'Form Chapter (with children)';
                chapterForm.reset();
                chapterForm.seq = (props.chapters?.length || 0) + 1;
                chapterForm.have_child = 1; // Can have children
                chapterForm.parent_id = null;
            }
        } else if (formType === 'noChild') {
            if (parent) {
                // Blue button on parent chapter: Add child chapter that CANNOT have children
                modalTitle.value = 'Form Single Chapter';
                chapterForm.reset();
                chapterForm.parent_id = parent.id;
                chapterForm.seq = (parent.children?.length || 0) + 1;
                chapterForm.have_child = 0; // Cannot have children
            } else {
                // Blue button on header: Add root chapter that CANNOT have children
                modalTitle.value = 'Form Single Chapter';
                chapterForm.reset();
                chapterForm.seq = (props.chapters?.length || 0) + 1;
                chapterForm.have_child = 0; // Cannot have children
                chapterForm.parent_id = null;
            }
        }
    } else if (type === 'edit') {
        modalTitle.value = 'Edit Chapter';
        chapterForm.title = chapter!.title;
        
        // Determine if editing a child or parent chapter
        if (chapter!.parent_id) {
            // Editing a child chapter - find parent and position
            const parentChapter = props.chapters?.find(c => c.id === chapter!.parent_id);
            if (parentChapter) {
                selectedChapterParent.value = parentChapter;
                const pos = (parentChapter.children?.findIndex(c => c.id === chapter!.id) ?? -1) + 1;
                chapterForm.seq = pos || null;
            } else {
                // Parent not found in root chapters, might be a grandchild
                // Search in all children
                for (const rootChapter of props.chapters || []) {
                    const foundParent = rootChapter.children?.find(c => c.id === chapter!.parent_id);
                    if (foundParent) {
                        selectedChapterParent.value = foundParent;
                        const pos = (foundParent.children?.findIndex(c => c.id === chapter!.id) ?? -1) + 1;
                        chapterForm.seq = pos || null;
                        break;
                    }
                }
            }
        } else {
            // Editing a root chapter
            selectedChapterParent.value = null;
            const pos = (props.chapters?.findIndex(c => c.id === chapter!.id) ?? -1) + 1;
            chapterForm.seq = pos || null;
        }
    } else if (type === 'delete') {
        modalTitle.value = 'Hapus';
    }
    
    modalOpen.value = true;
};

const handleChapterSubmit = () => {
    const topic2Id = props.selectedTopic2?.id;
    if (!topic2Id) return;
    
    if (modalType.value === 'add') {
        chapterForm.post(`/topic2/${topic2Id}/chapter`, {
            onSuccess: () => {
                modalOpen.value = false;
                chapterForm.reset();
            },
        });
    } else if (modalType.value === 'edit' && selectedChapter.value) {
        chapterForm.put(`/topic2/chapter/${selectedChapter.value.id}`, {
            onSuccess: () => {
                modalOpen.value = false;
                chapterForm.reset();
            },
        });
    }
};

const handleChapterDelete = () => {
    if (selectedChapter.value) {
        router.delete(`/topic2/chapter/${selectedChapter.value.id}`, {
            onSuccess: () => modalOpen.value = false,
        });
    }
};

const navigateToContent = (chapterId: number) => {
    window.open(`/topic2/chapter/${chapterId}/content`, '_blank');
};

// Article and picture dialogs
const dialogChapter = ref<Topic2Chapter | null>(null);
const contentDialogOpen = ref(false);
const imagesDialogOpen = ref(false);

const openContentDialog = (chapter: Topic2Chapter) => {
    dialogChapter.value = chapter;
    contentDialogOpen.value = true;
};

const openImagesDialog = (chapter: Topic2Chapter) => {
    dialogChapter.value = chapter;
    imagesDialogOpen.value = true;
};

// Video modal states
const videoModalOpen = ref(false);
const selectedChapterForVideo = ref<Topic2Chapter | null>(null);
const selectedVideoCategory = ref<any | null>(null);

// Video modal pagination
const videoModalItemsPerPage = ref(10);
const videoModalCurrentPage = ref(1);
const videoModalSearchQuery = ref('');

// Filtered and paginated video categories
const filteredVideoCategories = computed(() => {
    if (!videoModalSearchQuery.value) return props.videoCategories;
    const query = videoModalSearchQuery.value.toLowerCase();
    return props.videoCategories.filter(video => 
        video.title.toLowerCase().includes(query)
    );
});

const paginatedVideoCategories = computed(() => {
    const start = (videoModalCurrentPage.value - 1) * videoModalItemsPerPage.value;
    const end = start + videoModalItemsPerPage.value;
    return filteredVideoCategories.value.slice(start, end);
});

const videoModalTotalPages = computed(() => Math.ceil(filteredVideoCategories.value.length / videoModalItemsPerPage.value));
const videoModalShowingFrom = computed(() => filteredVideoCategories.value.length === 0 ? 0 : (videoModalCurrentPage.value - 1) * videoModalItemsPerPage.value + 1);
const videoModalShowingTo = computed(() => Math.min(videoModalCurrentPage.value * videoModalItemsPerPage.value, filteredVideoCategories.value.length));

const goToVideoModalPage = (page: number) => {
    if (page >= 1 && page <= videoModalTotalPages.value) {
        videoModalCurrentPage.value = page;
    }
};

const openVideoModal = (chapter: Topic2Chapter) => {
    selectedChapterForVideo.value = chapter;
    selectedVideoCategory.value = null;
    videoModalSearchQuery.value = '';
    videoModalCurrentPage.value = 1;
    videoModalOpen.value = true;
};

const selectVideoCategory = (video: any) => {
    selectedVideoCategory.value = video;
};

const handleVideoSubmit = () => {
    if (!selectedChapterForVideo.value) return;
    
    router.put(`/topic2/chapter/${selectedChapterForVideo.value.id}/video`, {
        video_category_id: selectedVideoCategory.value?.id || null,
    }, {
        onSuccess: () => {
            videoModalOpen.value = false;
            selectedChapterForVideo.value = null;
            selectedVideoCategory.value = null;
        },
    });
};

// Scroll preservation
const leftPanelScroll = ref<HTMLElement | null>(null);

onMounted(() => {
    if (leftPanelScroll.value) {
        const savedScroll = sessionStorage.getItem('topic2-category-left-panel');
        if (savedScroll) {
            leftPanelScroll.value.scrollTop = parseInt(savedScroll);
        }
    }
});

const saveLeftPanelScroll = () => {
    if (leftPanelScroll.value) {
        sessionStorage.setItem('topic2-category-left-panel', leftPanelScroll.value.scrollTop.toString());
    }
};
</script>

<template>
    <Head title="Topik 2" />

    <DashboardLayout :user="user">
        <div class="flex h-[calc(100vh-48px)] flex-col overflow-hidden bg-[#d3dce6] p-6">
            <h1 class="mb-6 text-xl text-gray-600">Topik 2</h1>

            <div class="flex flex-1 gap-6 overflow-hidden">
                <!-- Left Panel: Category List -->
                <div class="flex flex-col overflow-hidden" :class="props.selectedTopic2 ? 'w-1/2' : 'w-full max-w-3xl mx-auto'">
                    <!-- Header -->
                    <div class="flex items-center justify-between rounded-t bg-[#f0ad4e] px-4 py-2 text-white">
                        <span class="font-medium">Kategori</span>
                        <button
                            @click="openModal('add')"
                            class="flex h-6 w-6 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]"
                        >
                            <Icon icon="mdi:plus" class="h-4 w-4" />
                        </button>
                    </div>

                    <!-- Category List -->
                    <div ref="leftPanelScroll" class="flex-1 space-y-4 overflow-y-auto bg-white p-4" @scroll="saveLeftPanelScroll">
                        <template v-if="categories.length">
                            <Card
                                v-for="category in categories"
                                :key="category.id"
                                class="overflow-hidden rounded-none border-t-4 border-t-[#f0ad4e] shadow-sm"
                            >
                                <!-- Category Header -->
                                <div class="flex items-center justify-between border-b border-gray-200 px-4 py-3">
                                    <span class="font-medium text-gray-700">{{ category.title }}</span>
                                    <div class="flex items-center gap-1">
                                        <button
                                            @click="openTopic2Modal('add', undefined, category)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]"
                                            title="Add Topic2"
                                        >
                                            <Icon icon="mdi:navigation-variant" class="h-4 w-4" />
                                        </button>
                                        <button
                                            @click="openTopic2Modal('add', undefined, category)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]"
                                            title="Add Topic2"
                                        >
                                            <Icon icon="mdi:plus" class="h-4 w-4" />
                                        </button>
                                        <button
                                            @click="openModal('edit', category)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]"
                                            title="Edit"
                                        >
                                            <Icon icon="mdi:pencil" class="h-4 w-4" />
                                        </button>
                                        <button
                                            @click="openModal('delete', category)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]"
                                            title="Delete"
                                        >
                                            <Icon icon="mdi:delete" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>

                                <!-- Topics2 (Children) -->
                                <div v-if="category.topics2?.length">
                                    <div
                                        v-for="topic2 in category.topics2"
                                        :key="topic2.id"
                                        class="flex items-center justify-between border-b border-gray-100 px-4 py-2 last:border-b-0 cursor-pointer hover:bg-gray-50"
                                        :class="{ 'bg-blue-50 ring-2 ring-blue-200': props.selectedTopic2?.id === topic2.id }"
                                        @click="router.visit(`/topic2/${topic2.id}`, { preserveScroll: true })"
                                    >
                                        <div class="min-w-0 pr-2">
                                            <span class="text-sm text-gray-600">{{ topic2.title }}</span>
                                            <span v-if="emptyCounts[topic2.id]" class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-red-800">
                                                {{ emptyCounts[topic2.id] }} bab kosong
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-1" @click.stop>
                                            <button
                                                @click="router.visit(`/topic2/${topic2.id}`, { preserveScroll: true })"
                                                class="flex h-7 w-7 items-center justify-center rounded bg-[#5bc0de] text-white hover:bg-[#46b8da]"
                                            >
                                                <Icon icon="mdi:navigation-variant" class="h-4 w-4" />
                                            </button>
                                            <button
                                                @click="openTopic2Modal('edit', topic2, category)"
                                                class="flex h-7 w-7 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]"
                                            >
                                                <Icon icon="mdi:pencil" class="h-4 w-4" />
                                            </button>
                                            <button
                                                @click="openTopic2Modal('delete', topic2)"
                                                class="flex h-7 w-7 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]"
                                            >
                                                <Icon icon="mdi:delete" class="h-4 w-4" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </Card>
                        </template>
                        <div v-else class="py-8 text-center text-gray-500">
                            Belum ada kategori
                        </div>
                    </div>
                </div>

                <!-- Right Panel: Chapter List (shown when topic2 is selected) -->
                <div v-if="props.selectedTopic2" :key="`topic2-${props.selectedTopic2.id}`" class="flex w-1/2 flex-col overflow-hidden">
                    <!-- Header -->
                    <div class="flex items-center justify-between rounded-t bg-[#f0ad4e] px-4 py-2 text-white">
                        <span class="font-medium">
                            {{ categories.find(c => c.id === props.selectedTopic2?.book_category_id)?.title || '' }}
                            {{ props.selectedTopic2?.book_category_id ? ' / ' : '' }}
                            {{ props.selectedTopic2?.title || '' }}
                        </span>
                        <button
                            @click="openChapterModal('add', 'group')"
                            class="flex h-6 w-6 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]"
                            title="Add Chapter"
                        >
                            <Icon icon="mdi:plus" class="h-4 w-4" />
                        </button>
                    </div>

                    <div v-if="props.chapters?.length" class="flex items-center justify-end border-b border-gray-200 bg-white px-4 py-2">
                        <label class="flex items-center gap-2 text-sm text-gray-600">
                            <input v-model="onlyEmpty" type="checkbox" class="h-4 w-4 rounded border-gray-300" />
                            Hanya yang isinya kosong ({{ emptyCount }})
                        </label>
                    </div>

                    <!-- Chapter List -->
                    <div class="flex-1 space-y-4 overflow-y-auto bg-white p-4">
                        <p v-if="onlyEmpty && emptyCount === 0" class="py-8 text-center text-gray-500">Semua bab sudah ada isinya.</p>
                        <template v-if="props.chapters?.length">
                            <Card
                                v-for="chapter in props.chapters"
                                :key="chapter.id"
                                v-show="isShown(chapter)"
                                class="overflow-hidden rounded-none border-t-4 border-t-[#f0ad4e] shadow-sm"
                            >
                                <!-- Parent Chapter Header -->
                                <div 
                                    class="flex items-center justify-between border-b border-gray-200 px-4 py-3"
                                    :class="chapter.have_child === 0 ? 'cursor-pointer hover:bg-gray-50' : ''"
                                    @click="chapter.have_child === 0 ? navigateToContent(chapter.id) : null"
                                >
                                    <span class="font-medium text-gray-700">{{ chapter.title }}</span>
                                    <div class="flex items-center gap-1" @click.stop>
                                        <button
                                            v-if="chapter.have_child === 1"
                                            @click="openChapterModal('add', 'group', undefined, chapter)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]"
                                            title="Add Chapter (with children)"
                                        >
                                            <Icon icon="mdi:plus" class="h-4 w-4" />
                                        </button>
                                        <button
                                            v-if="chapter.have_child === 1"
                                            @click="openChapterModal('add', 'noChild', undefined, chapter)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#5bc0de] text-white hover:bg-[#46b8da]"
                                            title="Add Single Chapter (no children)"
                                        >
                                            <Icon icon="mdi:plus" class="h-4 w-4" />
                                        </button>
                                        <button
                                            @click="openChapterModal('edit', undefined, chapter)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]"
                                            title="Edit"
                                        >
                                            <Icon icon="mdi:pencil" class="h-4 w-4" />
                                        </button>
                                        <button
                                            @click="openChapterModal('delete', undefined, chapter)"
                                            class="flex h-7 w-7 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]"
                                            title="Delete"
                                        >
                                            <Icon icon="mdi:delete" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>

                                <!-- Child Chapters (if any) -->
                                <div v-if="chapter.children?.length" class="space-y-4 p-4">
                                    <template v-for="child in chapter.children" :key="child.id">
                                        <!-- Child with have_child = 1: Display as Card -->
                                        <Card v-if="child.have_child === 1" v-show="isShown(child)" class="overflow-hidden rounded-none border-t-4 border-t-[#5bc0de] shadow-sm">
                                            <!-- Child Chapter Header -->
                                            <div class="flex items-center justify-between border-b border-gray-200 px-4 py-3">
                                                <span class="font-medium text-gray-700">{{ child.title }}</span>
                                                <div class="flex items-center gap-1" @click.stop>
                                                    <button
                                                        @click="openChapterModal('add', 'noChild', undefined, child)"
                                                        class="flex h-7 w-7 items-center justify-center rounded bg-[#5bc0de] text-white hover:bg-[#46b8da]"
                                                        title="Add final chapter"
                                                    >
                                                        <Icon icon="mdi:plus" class="h-4 w-4" />
                                                    </button>
                                                    <button
                                                        @click="openChapterModal('edit', undefined, child)"
                                                        class="flex h-7 w-7 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]"
                                                        title="Edit"
                                                    >
                                                        <Icon icon="mdi:pencil" class="h-4 w-4" />
                                                    </button>
                                                    <button
                                                        @click="openChapterModal('delete', undefined, child)"
                                                        class="flex h-7 w-7 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]"
                                                        title="Delete"
                                                    >
                                                        <Icon icon="mdi:delete" class="h-4 w-4" />
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Grandchildren (if any) -->
                                            <div v-if="child.children?.length">
                                                <div
                                                    v-for="grandchild in child.children"
                                                    :key="grandchild.id"
                                                    v-show="isShown(grandchild)"
                                                    class="flex items-center justify-between border-b border-gray-100 px-4 py-2 last:border-b-0 cursor-pointer hover:bg-gray-50"
                                                    @click="navigateToContent(grandchild.id)"
                                                >
                                                    <div class="min-w-0">
                                                        <span class="text-sm text-gray-600">{{ grandchild.title }}</span>
                                                        <ChapterStatus
                                                            :content-count="contentCounts[grandchild.id] ?? 0"
                                                            :image-count="imageCounts[grandchild.id] ?? 0"
                                                            :video="grandchild.video_category_id ? 'Video' : null"
                                                        />
                                                    </div>
                                                    <ChapterActions
                                                        :content-count="contentCounts[grandchild.id] ?? 0"
                                                        :image-count="imageCounts[grandchild.id] ?? 0"
                                                        :video-icon="grandchild.video_category_id ? 'mdi:video' : 'mdi:video-outline'"
                                                        :video-title="grandchild.video_category_id ? 'Link ke Video' : 'Pilih video'"
                                                        @click.stop
                                                        @content="openContentDialog(grandchild)"
                                                        @images="openImagesDialog(grandchild)"
                                                        @video="openVideoModal(grandchild)"
                                                        @edit="openChapterModal('edit', undefined, grandchild)"
                                                        @delete="openChapterModal('delete', undefined, grandchild)"
                                                    />
                                                </div>
                                            </div>
                                        </Card>

                                        <!-- Child with have_child = 0: Display as simple list item -->
                                        <div
                                            v-else
                                            v-show="isShown(child)"
                                            class="flex items-center justify-between border-b border-gray-100 px-4 py-2 cursor-pointer hover:bg-gray-50"
                                            @click="navigateToContent(child.id)"
                                        >
                                            <div class="min-w-0">
                                                <span class="text-sm text-gray-600">{{ child.title }}</span>
                                                <ChapterStatus
                                                    :content-count="contentCounts[child.id] ?? 0"
                                                    :image-count="imageCounts[child.id] ?? 0"
                                                    :video="child.video_category_id ? 'Video' : null"
                                                />
                                            </div>
                                            <ChapterActions
                                                :content-count="contentCounts[child.id] ?? 0"
                                                :image-count="imageCounts[child.id] ?? 0"
                                                :video-icon="child.video_category_id ? 'mdi:video' : 'mdi:video-outline'"
                                                :video-title="child.video_category_id ? 'Link ke Video' : 'Pilih video'"
                                                @click.stop
                                                @content="openContentDialog(child)"
                                                @images="openImagesDialog(child)"
                                                @video="openVideoModal(child)"
                                                @edit="openChapterModal('edit', undefined, child)"
                                                @delete="openChapterModal('delete', undefined, child)"
                                            />
                                        </div>
                                    </template>
                                </div>
                            </Card>
                        </template>
                        <div v-else class="py-8 text-center text-gray-500">
                            Belum ada chapter
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal -->
        <Dialog :open="modalOpen" @update:open="modalOpen = $event">
            <DialogContent class="top-[10%] max-w-[95vw] translate-y-0 sm:max-w-md">
                <DialogHeader>
                    <DialogTitle class="truncate">{{ modalTitle }}</DialogTitle>
                </DialogHeader>

                <div class="w-full overflow-hidden py-4">
                    <!-- View Modal -->
                    <div v-if="modalType === 'view'">
                        <p class="text-sm text-gray-600">
                            Detail: <strong>{{ selectedItem?.title }}</strong>
                        </p>
                    </div>

                    <!-- Category Add/Edit Modal -->
                    <form v-else-if="(modalType === 'add' || modalType === 'edit') && modalContext === 'category'" @submit.prevent="handleSubmit" class="space-y-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700">Nama Kategori</label>
                            <Input v-model="form.title" placeholder="Masukkan nama kategori" />
                        </div>
                        
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700">Urutan</label>
                            <Popover :open="comboboxOpen" @update:open="comboboxOpen = $event">
                                <PopoverTrigger as-child>
                                    <Button
                                        variant="outline"
                                        role="combobox"
                                        :aria-expanded="comboboxOpen"
                                        class="w-full justify-between overflow-hidden"
                                    >
                                        <span class="truncate">{{ selectedUrutanLabel }}</span>
                                        <Icon icon="mdi:unfold-more-horizontal" class="ml-2 h-4 w-4 shrink-0 opacity-50" />
                                    </Button>
                                </PopoverTrigger>
                                <PopoverContent class="w-[--reka-popover-trigger-width] p-0" align="start">
                                    <Command>
                                        <CommandInput placeholder="Cari urutan..." />
                                        <CommandEmpty>Tidak ditemukan.</CommandEmpty>
                                        <CommandList>
                                            <CommandGroup>
                                                <CommandItem
                                                    v-for="option in urutanOptions"
                                                    :key="option.position"
                                                    :value="option.label"
                                                    @select="selectUrutan(option.position)"
                                                    class="overflow-hidden"
                                                >
                                                    <Icon
                                                        icon="mdi:check"
                                                        :class="cn('mr-2 h-4 w-4', form.seq === option.position ? 'opacity-100' : 'opacity-0')"
                                                    />
                                                    <span class="truncate">{{ option.label }}</span>
                                                </CommandItem>
                                            </CommandGroup>
                                        </CommandList>
                                    </Command>
                                </PopoverContent>
                            </Popover>
                        </div>

                        <div class="flex justify-end gap-2 pt-2">
                            <Button type="button" variant="outline" @click="modalOpen = false">Batal</Button>
                            <Button 
                                type="submit" 
                                :class="modalType === 'add' ? 'bg-[#5cb85c] hover:bg-[#4cae4c]' : 'bg-[#f0ad4e] hover:bg-[#eea236]'" 
                                :disabled="form.processing"
                            >
                                {{ modalType === 'add' ? 'Simpan' : 'Update' }}
                            </Button>
                        </div>
                    </form>

                    <!-- Topic2 Add/Edit Modal -->
                    <form v-else-if="(modalType === 'add' || modalType === 'edit') && modalContext === 'topic2'" @submit.prevent="handleTopic2Submit" class="space-y-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700">Judul <span class="text-red-500">*</span></label>
                            <Input v-model="topic2Form.title" placeholder="Masukkan judul" />
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700">Urutan</label>
                            <Popover :open="comboboxOpen" @update:open="comboboxOpen = $event">
                                <PopoverTrigger as-child>
                                    <Button
                                        variant="outline"
                                        role="combobox"
                                        :aria-expanded="comboboxOpen"
                                        class="w-full justify-between overflow-hidden"
                                    >
                                        <span class="truncate">{{ selectedUrutanLabel }}</span>
                                        <Icon icon="mdi:unfold-more-horizontal" class="ml-2 h-4 w-4 shrink-0 opacity-50" />
                                    </Button>
                                </PopoverTrigger>
                                <PopoverContent class="w-[--reka-popover-trigger-width] p-0" align="start">
                                    <Command>
                                        <CommandInput placeholder="Cari urutan..." />
                                        <CommandEmpty>Tidak ditemukan.</CommandEmpty>
                                        <CommandList>
                                            <CommandGroup>
                                                <CommandItem
                                                    v-for="option in urutanOptions"
                                                    :key="option.position"
                                                    :value="option.label"
                                                    @select="selectUrutan(option.position)"
                                                    class="overflow-hidden"
                                                >
                                                    <Icon
                                                        icon="mdi:check"
                                                        :class="cn('mr-2 h-4 w-4', topic2Form.seq === option.position ? 'opacity-100' : 'opacity-0')"
                                                    />
                                                    <span class="truncate">{{ option.label }}</span>
                                                </CommandItem>
                                            </CommandGroup>
                                        </CommandList>
                                    </Command>
                                </PopoverContent>
                            </Popover>
                        </div>

                        <div class="flex justify-end gap-2 pt-2">
                            <Button type="button" variant="outline" @click="modalOpen = false">Batal</Button>
                            <Button 
                                type="submit" 
                                :class="modalType === 'add' ? 'bg-[#5cb85c] hover:bg-[#4cae4c]' : 'bg-[#f0ad4e] hover:bg-[#eea236]'" 
                                :disabled="topic2Form.processing"
                            >
                                {{ modalType === 'add' ? 'Simpan' : 'Update' }}
                            </Button>
                        </div>
                    </form>

                    <!-- Chapter Add/Edit Modal -->
                    <form v-else-if="(modalType === 'add' || modalType === 'edit') && modalContext === 'chapter'" @submit.prevent="handleChapterSubmit" class="w-full space-y-4">
                        <div class="w-full">
                            <label class="mb-1 block text-sm font-medium text-gray-700">Chapter</label>
                            <Input v-model="chapterForm.title" placeholder="Masukkan chapter" class="w-full" />
                        </div>

                        <div class="w-full">
                            <label class="mb-1 block text-sm font-medium text-gray-700">Urutan</label>
                            <Popover :open="comboboxOpen" @update:open="comboboxOpen = $event">
                                <PopoverTrigger as-child>
                                    <Button
                                        variant="outline"
                                        role="combobox"
                                        :aria-expanded="comboboxOpen"
                                        class="w-full justify-between overflow-hidden"
                                    >
                                        <span class="truncate">{{ selectedUrutanLabel }}</span>
                                        <Icon icon="mdi:unfold-more-horizontal" class="ml-2 h-4 w-4 shrink-0 opacity-50" />
                                    </Button>
                                </PopoverTrigger>
                                <PopoverContent class="w-[--reka-popover-trigger-width] p-0" align="start">
                                    <Command>
                                        <CommandInput placeholder="Cari urutan..." />
                                        <CommandEmpty>Tidak ditemukan.</CommandEmpty>
                                        <CommandList>
                                            <CommandGroup>
                                                <CommandItem
                                                    v-for="option in urutanOptions"
                                                    :key="option.position"
                                                    :value="option.label"
                                                    @select="selectUrutan(option.position)"
                                                    class="overflow-hidden"
                                                >
                                                    <Icon
                                                        icon="mdi:check"
                                                        :class="cn('mr-2 h-4 w-4', chapterForm.seq === option.position ? 'opacity-100' : 'opacity-0')"
                                                    />
                                                    <span class="truncate">{{ option.label }}</span>
                                                </CommandItem>
                                            </CommandGroup>
                                        </CommandList>
                                    </Command>
                                </PopoverContent>
                            </Popover>
                        </div>

                        <div class="flex justify-end gap-2 pt-2">
                            <Button type="button" variant="outline" @click="modalOpen = false">Batal</Button>
                            <Button 
                                type="submit" 
                                :class="modalType === 'add' ? 'bg-[#5cb85c] hover:bg-[#4cae4c]' : 'bg-[#f0ad4e] hover:bg-[#eea236]'" 
                                :disabled="chapterForm.processing"
                            >
                                {{ modalType === 'add' ? 'Simpan' : 'Update' }}
                            </Button>
                        </div>
                    </form>

                    <!-- Delete Modal -->
                    <div v-else-if="modalType === 'delete'" class="space-y-4">
                        <p class="text-sm text-gray-600">
                            Apakah Anda yakin ingin menghapus <strong>{{ modalContext === 'chapter' ? selectedChapter?.title : (modalContext === 'topic2' ? selectedTopic2ForModal?.title : selectedItem?.title) }}</strong>?
                        </p>
                        <div class="flex justify-end gap-2">
                            <Button variant="outline" @click="modalOpen = false">Batal</Button>
                            <Button class="bg-[#d9534f] hover:bg-[#d43f3a]" @click="modalContext === 'chapter' ? handleChapterDelete() : (modalContext === 'topic2' ? handleTopic2Delete() : handleDelete())">
                                Hapus
                            </Button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>

        <!-- Video Selection Modal -->
        <Dialog :open="videoModalOpen" @update:open="videoModalOpen = $event">
            <DialogContent class="top-[5%] max-h-[90vh] translate-y-0 flex flex-col overflow-hidden sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>Pilih Video untuk: {{ selectedChapterForVideo?.title }}</DialogTitle>
                </DialogHeader>

                <div class="flex-1 overflow-hidden py-4">
                    <div class="flex h-full flex-col space-y-4">
                        <!-- Current selection -->
                        <div v-if="selectedChapterForVideo?.video_category_id" class="rounded bg-blue-50 p-3">
                            <p class="text-sm font-medium text-blue-900">Video saat ini:</p>
                            <a 
                                :href="`/video/video-category/${selectedChapterForVideo.video_category_id}`"
                                target="_blank"
                                class="text-sm text-blue-700 hover:underline cursor-pointer"
                            >
                                {{ videoCategories.find(v => v.id === selectedChapterForVideo?.video_category_id)?.title || 'Unknown' }}
                            </a>
                        </div>

                        <!-- Controls -->
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-2">
                                <select 
                                    v-model="videoModalItemsPerPage" 
                                    class="rounded border border-gray-300 px-2 py-1 text-sm"
                                    @change="videoModalCurrentPage = 1"
                                >
                                    <option :value="10">10</option>
                                    <option :value="25">25</option>
                                    <option :value="50">50</option>
                                </select>
                                <span class="text-sm text-gray-600">items/page</span>
                            </div>
                            <Input 
                                v-model="videoModalSearchQuery"
                                placeholder="Search..."
                                class="h-8 w-48"
                                @input="videoModalCurrentPage = 1"
                            />
                        </div>

                        <!-- Table -->
                        <div class="flex-1 overflow-auto rounded border">
                            <table class="w-full">
                                <thead class="sticky top-0 bg-gray-50">
                                    <tr class="border-b border-gray-200">
                                        <th class="px-4 py-2 text-left text-sm font-medium text-gray-600">Title</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr 
                                        v-for="video in paginatedVideoCategories" 
                                        :key="video.id"
                                        @click="selectVideoCategory(video)"
                                        :class="[
                                            'cursor-pointer border-b border-gray-100 hover:bg-gray-50',
                                            selectedVideoCategory?.id === video.id ? 'bg-blue-50' : ''
                                        ]"
                                    >
                                        <td class="px-4 py-2 text-sm text-gray-600">{{ video.title }}</td>
                                    </tr>
                                    <tr v-if="paginatedVideoCategories.length === 0">
                                        <td class="px-4 py-8 text-center text-sm text-gray-500">
                                            Tidak ada data
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <div class="flex items-center justify-between border-t pt-2">
                            <div class="text-sm text-gray-600">
                                Showing {{ videoModalShowingFrom }} to {{ videoModalShowingTo }} of {{ filteredVideoCategories.length }} entries
                            </div>
                            <div class="flex items-center gap-1">
                                <button
                                    type="button"
                                    @click="goToVideoModalPage(videoModalCurrentPage - 1)"
                                    :disabled="videoModalCurrentPage === 1"
                                    class="flex h-8 items-center justify-center rounded border border-gray-300 bg-white px-3 text-sm hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    Previous
                                </button>
                                
                                <template v-for="page in videoModalTotalPages" :key="page">
                                    <button
                                        type="button"
                                        v-if="page === 1 || page === videoModalTotalPages || (page >= videoModalCurrentPage - 1 && page <= videoModalCurrentPage + 1)"
                                        @click="goToVideoModalPage(page)"
                                        :class="[
                                            'flex h-8 min-w-[32px] items-center justify-center rounded border px-2 text-sm',
                                            page === videoModalCurrentPage 
                                                ? 'border-[#337ab7] bg-[#337ab7] text-white hover:bg-[#286090]' 
                                                : 'border-gray-300 bg-white hover:bg-gray-50'
                                        ]"
                                    >
                                        {{ page }}
                                    </button>
                                    <span 
                                        v-else-if="page === videoModalCurrentPage - 2 || page === videoModalCurrentPage + 2"
                                        class="flex h-8 w-8 items-center justify-center text-gray-400"
                                    >
                                        ...
                                    </span>
                                </template>

                                <button
                                    type="button"
                                    @click="goToVideoModalPage(videoModalCurrentPage + 1)"
                                    :disabled="videoModalCurrentPage === videoModalTotalPages"
                                    class="flex h-8 items-center justify-center rounded border border-gray-300 bg-white px-3 text-sm hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    Next
                                </button>
                            </div>
                        </div>

                        <!-- Actions -->
                        <div class="flex justify-end gap-2 pt-2">
                            <Button type="button" variant="outline" @click="videoModalOpen = false">Batal</Button>
                            <Button 
                                v-if="selectedChapterForVideo?.video_category_id"
                                type="button"
                                variant="outline"
                                class="border-red-500 text-red-500 hover:bg-red-50"
                                @click="handleVideoSubmit()"
                            >
                                Hapus Video
                            </Button>
                            <Button 
                                type="button"
                                class="bg-[#5cb85c] hover:bg-[#4cae4c]" 
                                :disabled="!selectedVideoCategory"
                                @click="handleVideoSubmit()"
                            >
                                Pilih Video
                            </Button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>

        <ChapterContentDialog v-model:open="contentDialogOpen" base-url="/topic2" :chapter="dialogChapter" />
        <ChapterImagesDialog v-model:open="imagesDialogOpen" owner-type="topics2" :content-url="`/topic2/chapter/${dialogChapter?.id}/content`" :chapter="dialogChapter" />
    </DashboardLayout>
</template>
