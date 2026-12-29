<script setup lang="ts">
import { Icon } from '@iconify/vue';
import { router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import TiptapEditor from '@/components/TiptapEditor.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

interface Content {
    id: number;
    page: number;
    content: string;
}

const props = defineProps<{
    /** '/book' or '/topic2' */
    baseUrl: string;
    chapter: { id: number; title: string } | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const contentUrl = computed(() => `${props.baseUrl}/chapter/${props.chapter?.id}/content`);

const contents = ref<Content[] | null>(null);
const error = ref('');
const view = ref<'list' | 'form'>('list');
const editing = ref<Content | null>(null);
const deletingId = ref<number | null>(null);
const form = useForm({ page: 1, content: '' });

const excerpt = (html: string) =>
    (new DOMParser().parseFromString(html.replace(/<\/(p|div|h\d|li)>|<br\s*\/?>/gi, '$& '), 'text/html').body.textContent ?? '').trim().slice(0, 200);

const load = async () => {
    const id = props.chapter?.id;
    error.value = '';
    try {
        // Own query string, so the browser never shows this JSON for the page itself on "back".
        const { data } = await axios.get(contentUrl.value, { params: { json: 1 } });
        if (props.chapter?.id === id) contents.value = data.contents;
    } catch {
        if (props.chapter?.id === id) error.value = 'Isi artikel gagal dimuat. Tutup jendela ini, lalu coba lagi.';
    }
};

const openForm = (content: Content | null) => {
    editing.value = content;
    deletingId.value = null;
    form.defaults({
        page: content?.page ?? Math.max(0, ...(contents.value ?? []).map((c) => c.page)) + 1,
        content: content?.content ?? '',
    });
    form.reset();
    form.clearErrors();
    view.value = 'form';
};

watch(open, async (isOpen) => {
    if (!isOpen) return;
    contents.value = null;
    deletingId.value = null;
    view.value = 'list';
    await load();
    // An empty chapter has nothing to list, so go straight to writing.
    if (open.value && (contents.value as Content[] | null)?.length === 0) openForm(null);
});

const canDiscard = () => view.value !== 'form' || !form.isDirty || confirm('Isi artikel belum disimpan. Buang perubahan?');

const onOpenChange = (isOpen: boolean) => {
    if (!isOpen && !canDiscard()) return;
    open.value = isOpen;
};

const backToList = () => {
    if (canDiscard()) view.value = 'list';
};

const save = () => {
    const options = {
        only: ['contentCounts', 'emptyCounts', 'errors'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            view.value = 'list';
            load();
        },
    };
    if (editing.value) form.put(`${props.baseUrl}/content/${editing.value.id}`, options);
    else form.post(contentUrl.value, options);
};

const destroy = (content: Content) => {
    router.delete(`${props.baseUrl}/content/${content.id}`, {
        only: ['contentCounts', 'emptyCounts'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            deletingId.value = null;
            load();
        },
    });
};
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent class="top-[5%] flex max-h-[90vh] translate-y-0 flex-col sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle class="pr-6">Isi Artikel · {{ chapter?.title }}</DialogTitle>
            </DialogHeader>

            <p v-if="error" class="text-sm text-red-500" role="alert">{{ error }}</p>
            <p v-else-if="!contents" class="py-6 text-center text-sm text-gray-500">Memuat...</p>

            <template v-else-if="view === 'list'">
                <div class="flex items-center justify-between gap-2">
                    <a :href="contentUrl" target="_blank" class="text-sm text-[#337ab7] hover:underline">Buka halaman lengkap</a>
                    <Button size="sm" class="bg-[#5cb85c] hover:bg-[#4cae4c]" @click="openForm(null)">
                        <Icon icon="mdi:plus" class="mr-1 h-4 w-4" />
                        Tambah halaman
                    </Button>
                </div>
                <ul class="min-h-0 flex-1 overflow-y-auto rounded border border-gray-200">
                    <li
                        v-for="c in contents"
                        :key="c.id"
                        class="flex items-center gap-3 border-b border-gray-100 px-3 py-2 last:border-b-0"
                        :class="deletingId === c.id ? 'bg-red-50' : ''"
                    >
                        <template v-if="deletingId === c.id">
                            <span class="min-w-0 flex-1 text-sm text-red-700">Hapus halaman {{ c.page }}? Isinya tidak bisa dikembalikan.</span>
                            <Button size="sm" class="h-7 bg-[#d9534f] hover:bg-[#d43f3a]" @click="destroy(c)">Hapus</Button>
                            <Button size="sm" variant="outline" class="h-7" @click="deletingId = null">Batal</Button>
                        </template>
                        <template v-else>
                            <span class="w-8 shrink-0 text-sm font-medium text-gray-700 tabular-nums">{{ c.page }}</span>
                            <span class="line-clamp-2 min-w-0 flex-1 text-sm text-gray-600">{{ excerpt(c.content) || '(tanpa teks)' }}</span>
                            <button type="button" :title="`Edit halaman ${c.page}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]" @click="openForm(c)">
                                <Icon icon="mdi:pencil" class="h-4 w-4" />
                            </button>
                            <button type="button" :title="`Hapus halaman ${c.page}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]" @click="deletingId = c.id">
                                <Icon icon="mdi:delete" class="h-4 w-4" />
                            </button>
                        </template>
                    </li>
                    <li v-if="contents.length === 0" class="px-3 py-8 text-center text-sm text-gray-500">Belum ada isi.</li>
                </ul>
            </template>

            <form v-else class="flex min-h-0 flex-1 flex-col gap-4" @submit.prevent="save">
                <div class="min-h-0 flex-1 space-y-4 overflow-y-auto">
                    <div>
                        <label for="chapter-content-page" class="mb-1 block text-sm font-medium text-gray-700">Halaman</label>
                        <Input id="chapter-content-page" v-model.number="form.page" type="number" min="1" class="w-28" />
                        <p v-if="form.errors.page" class="mt-1 text-sm text-red-500">Isi nomor halaman.</p>
                    </div>
                    <div>
                        <span class="mb-1 block text-sm font-medium text-gray-700">Isi</span>
                        <TiptapEditor :key="editing?.id ?? 'new'" v-model="form.content" height="300px" />
                        <p v-if="form.errors.content" class="mt-1 text-sm text-red-500">Isi artikel wajib diisi.</p>
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="outline" @click="contents.length ? backToList() : onOpenChange(false)">Batal</Button>
                    <Button type="submit" :disabled="form.processing" :class="editing ? 'bg-[#f0ad4e] hover:bg-[#eea236]' : 'bg-[#5cb85c] hover:bg-[#4cae4c]'">
                        {{ editing ? 'Update' : 'Simpan' }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
