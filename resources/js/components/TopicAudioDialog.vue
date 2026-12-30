<script setup lang="ts">
import { Icon } from '@iconify/vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

interface Item {
    id: number;
    type: 'audio' | 'audio2';
    title: string;
    timestamp: string;
    source: string;
    content: { segment_id?: number };
}

interface Segment {
    id: number;
    title: string;
    timestamp: string;
    source: string;
}

interface Segments {
    data: Segment[];
    current_page: number;
    last_page: number;
    total: number;
}

const props = defineProps<{ chapter: { id: number; title: string } | null }>();

const open = defineModel<boolean>('open', { required: true });

const detailUrl = computed(() => `/topic/category/${props.chapter?.id}/detail`);

const items = ref<Item[] | null>(null);
const categories = ref<{ id: number; title: string }[]>([]);
const segments = ref<Segments | null>(null);
const view = ref<'list' | 'add'>('list');
const search = ref('');
const category = ref<number | ''>('');
const deletingId = ref<number | null>(null);
const busy = ref(false);
const loadError = ref('');
const saveError = ref('');

const linkedSegments = computed(() => new Set(items.value?.map((item) => item.content.segment_id)));

const load = async () => {
    const id = props.chapter?.id;
    try {
        // Own query string, so the browser never shows this JSON for the page itself on "back".
        const { data } = await axios.get(detailUrl.value, { params: { json: 1 } });
        if (props.chapter?.id !== id) return;
        items.value = data.items;
        categories.value = data.audio2Categories;
    } catch {
        if (props.chapter?.id === id) loadError.value = 'Daftar audio gagal dimuat. Tutup jendela ini, lalu coba lagi.';
    }
};

let request = 0;

const loadSegments = async (page = 1) => {
    const current = ++request;
    saveError.value = '';
    try {
        const { data } = await axios.get(detailUrl.value, {
            params: { json: 1, available: 1, item_search: search.value || undefined, item_category: category.value || undefined, item_page: page },
        });
        // A slow answer to an older search must not replace a newer one.
        if (current === request) segments.value = data;
    } catch {
        if (current === request) saveError.value = 'Segmen Audio 2 gagal dimuat. Coba cari lagi.';
    }
};

let searchTimer: ReturnType<typeof setTimeout> | undefined;

const onSearch = () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadSegments(), 300);
};

const openPicker = () => {
    search.value = '';
    category.value = '';
    segments.value = null;
    deletingId.value = null;
    view.value = 'add';
    loadSegments();
};

const backToList = () => {
    saveError.value = '';
    view.value = 'list';
};

watch(open, async (isOpen) => {
    if (!isOpen) return;
    items.value = null;
    loadError.value = '';
    saveError.value = '';
    deletingId.value = null;
    view.value = 'list';
    await load();
    // An empty chapter has nothing to list, so go straight to choosing.
    if (open.value && (items.value as Item[] | null)?.length === 0) openPicker();
});

const visit = () => ({
    only: ['contentCounts', 'emptyCounts', 'errors'],
    preserveScroll: true,
    preserveState: true,
    onStart: () => {
        busy.value = true;
        saveError.value = '';
    },
    onError: () => {
        saveError.value = 'Perubahan gagal disimpan. Coba lagi.';
    },
    onSuccess: () => {
        deletingId.value = null;
        return load();
    },
    onFinish: () => {
        busy.value = false;
    },
});

const add = (segment: Segment) => router.post(`/topic/category/${props.chapter?.id}/content`, { id_header: segment.id }, visit());
const destroy = (item: Item) => router.delete(`/topic/content/${item.id}`, visit());
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="top-[5%] flex max-h-[90vh] translate-y-0 flex-col sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle class="pr-6">{{ view === 'add' ? 'Tambah Audio' : 'Audio' }} · {{ chapter?.title }}</DialogTitle>
            </DialogHeader>

            <p v-if="loadError" class="text-sm text-red-500" role="alert">{{ loadError }}</p>
            <p v-else-if="!items" class="py-6 text-center text-sm text-gray-500">Memuat...</p>

            <template v-else>
                <p v-if="saveError" class="text-sm text-red-500" role="alert">{{ saveError }}</p>

                <template v-if="view === 'list'">
                    <div class="flex items-center justify-between gap-2">
                        <a :href="detailUrl" target="_blank" class="text-sm text-[#337ab7] hover:underline">Buka halaman lengkap (ubah urutan)</a>
                        <Button size="sm" class="bg-[#5cb85c] hover:bg-[#4cae4c]" @click="openPicker">
                            <Icon icon="mdi:plus" class="mr-1 h-4 w-4" />
                            Tambah audio
                        </Button>
                    </div>
                    <ul class="min-h-0 flex-1 overflow-y-auto rounded border border-gray-200">
                        <li
                            v-for="item in items"
                            :key="item.id"
                            class="flex items-center gap-3 border-b border-gray-100 px-3 py-2 last:border-b-0"
                            :class="deletingId === item.id ? 'bg-red-50' : ''"
                        >
                            <template v-if="deletingId === item.id">
                                <span class="min-w-0 flex-1 text-sm text-red-700">Hapus "{{ item.title }}" dari bab ini? Audionya sendiri tidak ikut terhapus.</span>
                                <Button size="sm" class="h-7 bg-[#d9534f] hover:bg-[#d43f3a]" :disabled="busy" @click="destroy(item)">Hapus</Button>
                                <Button size="sm" variant="outline" class="h-7" @click="deletingId = null">Batal</Button>
                            </template>
                            <template v-else>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm text-gray-700">{{ item.title }}</p>
                                    <p class="text-xs text-gray-500">{{ item.type === 'audio2' ? 'Audio 2' : 'Audio 1' }} · {{ item.source }} · {{ item.timestamp }}</p>
                                </div>
                                <button type="button" :title="`Hapus ${item.title}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]" @click="deletingId = item.id">
                                    <Icon icon="mdi:delete" class="h-4 w-4" />
                                </button>
                            </template>
                        </li>
                        <li v-if="items.length === 0" class="px-3 py-8 text-center text-sm text-gray-500">Belum ada audio.</li>
                    </ul>
                </template>

                <template v-else>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <select v-model="category" class="h-9 shrink-0 rounded-md border border-input bg-background px-2 text-sm" aria-label="Kategori Audio 2" @change="loadSegments()">
                            <option value="">Semua kategori</option>
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.title }}</option>
                        </select>
                        <Input v-model="search" aria-label="Cari segmen Audio 2" placeholder="Cari judul, episode, atau kode + waktu" @input="onSearch" />
                    </div>
                    <ul class="min-h-0 flex-1 overflow-y-auto rounded border border-gray-200">
                        <li v-for="segment in segments?.data" :key="segment.id" class="flex items-center gap-3 border-b border-gray-100 px-3 py-2 last:border-b-0">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-gray-700">{{ segment.title }}</p>
                                <p class="text-xs text-gray-500">{{ segment.source }} · {{ segment.timestamp }}</p>
                            </div>
                            <span v-if="linkedSegments.has(segment.id)" class="shrink-0 rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">Sudah ada</span>
                            <Button v-else size="sm" class="h-7 bg-[#5cb85c] hover:bg-[#4cae4c]" :disabled="busy" @click="add(segment)">Tambah</Button>
                        </li>
                        <li v-if="!segments" class="px-3 py-8 text-center text-sm text-gray-500">Memuat...</li>
                        <li v-else-if="segments.data.length === 0" class="px-3 py-8 text-center text-sm text-gray-500">Segmen tidak ditemukan.</li>
                    </ul>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2 text-sm text-gray-600">
                            <template v-if="segments">
                                <Button size="sm" variant="outline" :disabled="segments.current_page <= 1" @click="loadSegments(segments.current_page - 1)">Sebelumnya</Button>
                                <span class="tabular-nums">{{ segments.current_page }} / {{ segments.last_page }}</span>
                                <Button size="sm" variant="outline" :disabled="segments.current_page >= segments.last_page" @click="loadSegments(segments.current_page + 1)">Berikutnya</Button>
                            </template>
                        </div>
                        <Button size="sm" variant="outline" @click="backToList">Selesai ({{ items.length }} audio)</Button>
                    </div>
                </template>
            </template>
        </DialogContent>
    </Dialog>
</template>
