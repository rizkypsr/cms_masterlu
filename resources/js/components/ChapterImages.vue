<script setup lang="ts">
import { Icon } from '@iconify/vue';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

interface ChapterImage {
    id: number;
    url: string;
    width: number | null;
    height: number | null;
    seq: number;
}

interface Upload {
    key: number;
    file: File;
    status: 'waiting' | 'uploading' | 'failed';
    progress: number;
    error: string;
}

const props = defineProps<{
    ownerType: 'book' | 'topics2';
    chapterId: number;
    images: ChapterImage[];
}>();

const emit = defineEmits<{ busy: [value: boolean] }>();

const images = ref<ChapterImage[]>([...props.images]);
watch(
    () => props.images,
    (value) => (images.value = [...value]),
);

const error = ref('');
const announcement = ref('');

const errorMessage = (e: unknown): string => {
    if (axios.isAxiosError(e)) {
        const status = e.response?.status;
        const data = e.response?.data;
        const first = data?.errors ? (Object.values(data.errors)[0] as string[])[0] : null;

        if (first) return first;
        if (status === 413) return 'Ukuran gambar melebihi batas server.';
        if (status === 401 || status === 419) return 'Sesi login habis. Muat ulang halaman, lalu login lagi.';
        if ((status === 502 || status === 503) && data?.message) return data.message;
        if (!e.response) return 'Tidak bisa terhubung ke server.';
    }

    return 'Terjadi kesalahan di server. Coba lagi.';
};

// Upload: one file per request, so every file has its own progress and error and no request outgrows the server's limit.
const MAX_BYTES = 15 * 1024 * 1024;
const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const fileInput = ref<HTMLInputElement | null>(null);
const uploads = ref<Upload[]>([]);
const uploading = ref(false);
let nextKey = 0;

const rejectReason = (file: File): string => {
    if (!TYPES.includes(file.type)) return 'Format gambar harus JPG, PNG, atau WebP.';
    if (file.size > MAX_BYTES) return 'Ukuran gambar maksimal 15 MB.';
    return '';
};

const onFilesPicked = (event: Event) => {
    const input = event.target as HTMLInputElement;

    for (const file of Array.from(input.files ?? [])) {
        const reason = rejectReason(file);
        uploads.value.push({ key: nextKey++, file, status: reason ? 'failed' : 'waiting', progress: 0, error: reason });
    }
    input.value = '';
    runUploads();
};

const runUploads = async () => {
    if (uploading.value) return;
    uploading.value = true;

    let upload: Upload | undefined;
    while ((upload = uploads.value.find((u) => u.status === 'waiting'))) {
        await send(upload);
    }
    uploading.value = false;
};

const send = async (upload: Upload) => {
    upload.status = 'uploading';
    upload.progress = 0;

    const body = new FormData();
    body.append('owner_type', props.ownerType);
    body.append('chapter_id', String(props.chapterId));
    body.append('images[]', upload.file);

    try {
        const { data } = await axios.post('/chapter-images', body, {
            onUploadProgress: (e) => (upload.progress = Math.round((e.progress ?? 0) * 100)),
        });
        images.value = data.images;
        dismiss(upload);
    } catch (e) {
        upload.status = 'failed';
        upload.error = errorMessage(e);
    }
};

const retry = (upload: Upload) => {
    upload.status = 'waiting';
    upload.error = '';
    runUploads();
};

const dismiss = (upload: Upload) => (uploads.value = uploads.value.filter((u) => u.key !== upload.key));

// Order: dragging, or the arrow buttons for keyboard and touch
const saving = ref(false);
// Uploads replace the list when they finish, so the order is locked meanwhile.
const locked = computed(() => saving.value || uploading.value);
watch(locked, (value) => emit('busy', value));
const dragIndex = ref<number | null>(null);
const dropIndex = ref<number | null>(null);

const move = async (from: number, to: number) => {
    if (locked.value || from === to || to < 0 || to >= images.value.length) return;

    const before = images.value;
    const after = [...before];
    const [moved] = after.splice(from, 1);
    after.splice(to, 0, moved);

    images.value = after;
    error.value = '';
    saving.value = true;
    try {
        const { data } = await axios.put('/chapter-images/reorder', {
            owner_type: props.ownerType,
            chapter_id: props.chapterId,
            ids: after.map((image) => image.id),
        });
        images.value = data.images;
        announcement.value = `Gambar dipindah ke urutan ${to + 1}.`;
    } catch (e) {
        images.value = before;
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
};

const onDragStart = (index: number, event: DragEvent) => {
    dragIndex.value = index;
    event.dataTransfer?.setData('text/plain', String(index));
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
};

const endDrag = () => {
    dragIndex.value = null;
    dropIndex.value = null;
};

const onDrop = (index: number) => {
    const from = dragIndex.value;
    endDrag();
    if (from !== null) move(from, index);
};

// Delete
const imageToDelete = ref<ChapterImage | null>(null);
const deleteError = ref('');

const askDelete = (image: ChapterImage) => {
    deleteError.value = '';
    imageToDelete.value = image;
};

const confirmDelete = async () => {
    if (!imageToDelete.value) return;

    saving.value = true;
    deleteError.value = '';
    try {
        const { data } = await axios.delete(`/chapter-images/${imageToDelete.value.id}`);
        images.value = data.images;
        imageToDelete.value = null;
        announcement.value = 'Gambar dihapus.';
    } catch (e) {
        deleteError.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
};
</script>

<template>
    <section class="shrink-0 border-b border-gray-200 px-4 py-3" aria-label="Gambar bab">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0 text-sm">
                <h2 class="inline font-medium text-gray-700">Gambar ({{ images.length }})</h2>
                <span v-if="images.length > 1" class="ml-2 text-xs text-gray-500">
                    <span class="hidden sm:inline">Seret atau pakai</span><span class="sm:hidden">Pakai</span> tombol panah untuk mengubah urutan.
                </span>
                <span v-else-if="images.length === 0 && uploads.length === 0" class="ml-2 text-xs text-gray-500">Belum ada gambar. JPG, PNG, atau WebP, maksimal 15 MB. Gambar besar dikompres otomatis.</span>
            </div>
            <Button type="button" size="sm" class="shrink-0 bg-[#5cb85c] hover:bg-[#4cae4c]" @click="fileInput?.click()">
                <Icon icon="mdi:image-plus" class="mr-1 h-4 w-4" />
                Tambah gambar
            </Button>
            <input ref="fileInput" type="file" multiple accept="image/jpeg,image/png,image/webp" class="hidden" aria-label="Pilih gambar" @change="onFilesPicked" />
        </div>

        <p v-if="error" class="mt-2 text-sm text-red-500" role="alert">{{ error }}</p>
        <p class="sr-only" aria-live="polite">{{ announcement }}</p>

        <!-- Uploads in progress or failed -->
        <ul v-if="uploads.length" class="mt-2 max-h-32 space-y-1 overflow-y-auto">
            <li v-for="upload in uploads" :key="upload.key" class="flex items-center gap-2 rounded bg-gray-50 px-2 py-1 text-xs">
                <span class="max-w-[40%] shrink-0 truncate text-gray-700" :title="upload.file.name">{{ upload.file.name }}</span>
                <template v-if="upload.status === 'failed'">
                    <span class="min-w-0 flex-1 text-red-500" role="alert">{{ upload.error }}</span>
                    <button v-if="!rejectReason(upload.file)" type="button" class="shrink-0 px-1 py-1 text-[#337ab7] hover:underline" @click="retry(upload)">Coba lagi</button>
                    <button type="button" class="flex h-6 w-6 shrink-0 items-center justify-center rounded text-gray-500 hover:bg-gray-200" :aria-label="`Tutup pesan ${upload.file.name}`" @click="dismiss(upload)">
                        <Icon icon="mdi:close" class="h-4 w-4" />
                    </button>
                </template>
                <template v-else>
                    <span class="h-1.5 min-w-0 flex-1 overflow-hidden rounded bg-gray-200">
                        <span class="block h-full bg-[#5cb85c]" :style="{ width: `${upload.progress}%` }"></span>
                    </span>
                    <span class="shrink-0 text-gray-500 tabular-nums">
                        {{ upload.status === 'waiting' ? 'Menunggu' : upload.progress < 100 ? `${upload.progress}%` : 'Memproses...' }}
                    </span>
                </template>
            </li>
        </ul>

        <!-- Pictures -->
        <ol v-if="images.length" class="mt-2 flex gap-3 overflow-x-auto pb-1">
            <li
                v-for="(image, index) in images"
                :key="image.id"
                :draggable="!locked"
                :class="[
                    'w-36 shrink-0 overflow-hidden rounded border bg-white',
                    dropIndex === index && dragIndex !== null && dragIndex !== index ? 'border-[#337ab7] ring-2 ring-[#337ab7]/40' : 'border-gray-200',
                    dragIndex === index ? 'opacity-40' : '',
                    locked ? '' : 'cursor-grab',
                ]"
                @dragstart="onDragStart(index, $event)"
                @dragend="endDrag"
                @dragover.prevent="dropIndex = index"
                @drop.prevent="onDrop(index)"
            >
                <a :href="image.url" target="_blank" rel="noopener noreferrer" draggable="false" :aria-label="`Buka gambar ${index + 1}`" class="block h-24 bg-gray-100">
                    <img :src="image.url" :alt="`Gambar ${index + 1}`" :width="image.width ?? undefined" :height="image.height ?? undefined" loading="lazy" draggable="false" class="h-full w-full object-contain" />
                </a>
                <div class="flex items-center gap-1 px-1.5 py-1">
                    <span class="flex-1 text-xs font-medium text-gray-600 tabular-nums">{{ index + 1 }}</span>
                    <button
                        type="button"
                        :disabled="locked || index === 0"
                        :aria-label="`Geser gambar ${index + 1} ke kiri`"
                        title="Geser ke kiri"
                        class="flex h-7 w-7 items-center justify-center rounded bg-gray-100 text-gray-600 hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="move(index, index - 1)"
                    >
                        <Icon icon="mdi:arrow-left" class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        :disabled="locked || index === images.length - 1"
                        :aria-label="`Geser gambar ${index + 1} ke kanan`"
                        title="Geser ke kanan"
                        class="flex h-7 w-7 items-center justify-center rounded bg-gray-100 text-gray-600 hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="move(index, index + 1)"
                    >
                        <Icon icon="mdi:arrow-right" class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        :disabled="locked"
                        :aria-label="`Hapus gambar ${index + 1}`"
                        title="Hapus"
                        class="flex h-7 w-7 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a] disabled:cursor-not-allowed disabled:opacity-40"
                        @click="askDelete(image)"
                    >
                        <Icon icon="mdi:delete" class="h-4 w-4" />
                    </button>
                </div>
            </li>
        </ol>

        <Dialog :open="imageToDelete !== null" @update:open="(open) => !open && !saving && (imageToDelete = null)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Hapus Gambar</DialogTitle>
                    <DialogDescription>Gambar ini akan dihapus permanen dan tidak tampil lagi di website.</DialogDescription>
                </DialogHeader>
                <img v-if="imageToDelete" :src="imageToDelete.url" alt="Gambar yang akan dihapus" class="max-h-60 w-full rounded bg-gray-100 object-contain" />
                <p v-if="deleteError" class="text-sm text-red-500" role="alert">{{ deleteError }}</p>
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="outline" :disabled="saving" @click="imageToDelete = null">Batal</Button>
                    <Button type="button" class="bg-[#d9534f] hover:bg-[#d43f3a]" :disabled="saving" @click="confirmDelete">
                        {{ saving ? 'Menghapus...' : 'Hapus' }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </section>
</template>
