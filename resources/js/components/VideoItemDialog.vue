<script setup lang="ts">
import { Icon } from '@iconify/vue';
import { router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

export type VideoDialogMode = 'video' | 'subtitle' | 'sub-videos';

interface Video {
    id: number;
    title: string;
    synopsis: string | null;
    url: string | null;
    url_audio: string | null;
    subtitles_count: number;
}

interface Group {
    id: number;
    name: string;
    videos: Video[];
}

const props = defineProps<{
    /** Row of the video list. */
    item: { id: number; title: string } | null;
    mode: VideoDialogMode;
}>();

const open = defineModel<boolean>('open', { required: true });

const detailUrl = computed(() => `/video/video-category/${props.item?.id}`);
const heading = computed(() => ({ video: 'Link Video', subtitle: 'Subtitle', 'sub-videos': 'Sub-video' })[props.mode]);

const loaded = ref(false);
const loadError = ref('');
const saveError = ref('');
const video = ref<Video | null>(null);
const groups = ref<Group[]>([]);

/** Within "sub-videos": the list, the form, or the subtitles of one sub-video. */
const subView = ref<'list' | 'form' | 'subtitle'>('list');
const editing = ref<Video | null>(null);
const subtitleOf = ref<Video | null>(null);
const deletingId = ref<number | null>(null);
const deletingSubtitles = ref(false);
const deleting = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);

const form = useForm({ title: '', synopsis: '', url: '', url_audio: '', group_id: null as number | null, new_group_name: '' });
const srtForm = useForm({ srt_file: null as File | null });

const screen = computed(() => {
    if (props.mode === 'video' || (props.mode === 'sub-videos' && subView.value === 'form')) return 'form';
    if (props.mode === 'subtitle' || subView.value === 'subtitle') return 'subtitle';
    return 'list';
});
const isSubVideo = computed(() => props.mode === 'sub-videos');
const srtError = computed(() => Object.values(srtForm.errors)[0]);

const load = async () => {
    const id = props.item?.id;
    try {
        // Own query string, so the browser never shows this JSON for the page itself on "back".
        const { data } = await axios.get(detailUrl.value, { params: { json: 1 } });
        if (props.item?.id !== id) return;
        video.value = data.video;
        groups.value = data.subVideos;
        const target = subtitleOf.value;
        if (target) {
            subtitleOf.value = [data.video, ...data.subVideos.flatMap((group: Group) => group.videos)].find((v) => v?.id === target.id) ?? null;
        }
        loaded.value = true;
    } catch {
        if (props.item?.id === id) loadError.value = 'Data video gagal dimuat. Tutup jendela ini, lalu coba lagi.';
    }
};

const fillForm = (source: Video | null, title = '') => {
    form.defaults({
        title: source?.title ?? title,
        synopsis: source?.synopsis ?? '',
        url: source?.url ?? '',
        url_audio: source?.url_audio ?? '',
        group_id: groups.value[0]?.id ?? null,
        new_group_name: '',
    });
    form.reset();
    form.clearErrors();
};

const openSubForm = (child: Video | null) => {
    editing.value = child;
    deletingId.value = null;
    fillForm(child);
    subView.value = 'form';
};

const openSubtitles = (target: Video | null) => {
    subtitleOf.value = target;
    deletingSubtitles.value = false;
    deletingId.value = null;
    srtForm.reset();
    srtForm.clearErrors();
    subView.value = 'subtitle';
};

watch(open, async (isOpen) => {
    if (!isOpen) return;
    loaded.value = false;
    loadError.value = '';
    saveError.value = '';
    subView.value = 'list';
    editing.value = null;
    subtitleOf.value = null;
    deletingId.value = null;
    deletingSubtitles.value = false;
    await load();
    if (!open.value || !loaded.value) return;
    if (props.mode === 'video') fillForm(video.value, props.item?.title);
    if (props.mode === 'subtitle') openSubtitles(video.value);
});

const canDiscard = () => !loaded.value || screen.value !== 'form' || !form.isDirty || confirm('Perubahan belum disimpan. Buang perubahan?');

const onOpenChange = (isOpen: boolean) => {
    if (!isOpen && (srtForm.processing || !canDiscard())) return;
    open.value = isOpen;
};

const backToList = () => {
    if (canDiscard()) subView.value = 'list';
};

const visit = (onSuccess: () => unknown) => ({
    only: ['videoStatuses', 'emptyCounts', 'errors'],
    preserveScroll: true,
    preserveState: true,
    onSuccess,
});

const save = () => {
    if (!isSubVideo.value) {
        const options = visit(() => {
            open.value = false;
        });
        if (video.value) form.put(`/video/item/${video.value.id}`, options);
        else form.post(`${detailUrl.value}/video`, options);
        return;
    }

    if (!editing.value && !form.group_id && !form.new_group_name.trim()) {
        form.setError('new_group_name', 'Isi nama grup.');
        return;
    }
    const options = visit(async () => {
        await load();
        subView.value = 'list';
    });
    if (editing.value) form.put(`/video/sub-video-child/${editing.value.id}`, options);
    else form.post(`${detailUrl.value}/sub-video`, options);
};

const destroy = (url: string) => {
    saveError.value = '';
    router.delete(url, {
        ...visit(() => {
            deletingId.value = null;
            deletingSubtitles.value = false;
            return load();
        }),
        onStart: () => {
            deleting.value = true;
        },
        onError: () => {
            saveError.value = 'Gagal menghapus. Coba lagi.';
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
};

const upload = () => {
    if (!subtitleOf.value) return;
    srtForm.post(`/video/subtitle/${subtitleOf.value.id}/upload-srt`, {
        ...visit(() => {
            srtForm.reset();
            if (fileInput.value) fileInput.value.value = '';
            return load();
        }),
        forceFormData: true,
    });
};
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent class="top-[5%] flex max-h-[90vh] translate-y-0 flex-col" :class="mode === 'sub-videos' ? 'sm:max-w-3xl' : 'sm:max-w-xl'">
            <DialogHeader>
                <DialogTitle class="pr-6">{{ heading }} · {{ item?.title }}</DialogTitle>
            </DialogHeader>

            <p v-if="loadError" class="text-sm text-red-500" role="alert">{{ loadError }}</p>
            <p v-else-if="!loaded" class="py-6 text-center text-sm text-gray-500">Memuat...</p>

            <form v-else-if="screen === 'form'" class="flex min-h-0 flex-1 flex-col gap-4" @submit.prevent="save">
                <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-1">
                    <template v-if="isSubVideo && !editing">
                        <div v-if="groups.length">
                            <label for="video-group" class="mb-1 block text-sm font-medium text-gray-700">Grup</label>
                            <select id="video-group" v-model="form.group_id" class="h-9 w-full rounded-md border border-input bg-background px-3 text-sm">
                                <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
                                <option :value="null">Buat grup baru</option>
                            </select>
                        </div>
                        <div v-if="!form.group_id">
                            <label for="video-new-group" class="mb-1 block text-sm font-medium text-gray-700">Nama grup baru</label>
                            <Input id="video-new-group" v-model="form.new_group_name" maxlength="255" />
                            <p v-if="form.errors.new_group_name" class="mt-1 text-sm text-red-500">{{ form.errors.new_group_name }}</p>
                        </div>
                    </template>
                    <div>
                        <label for="video-title" class="mb-1 block text-sm font-medium text-gray-700">Judul</label>
                        <Input id="video-title" v-model="form.title" maxlength="255" />
                        <p v-if="form.errors.title" class="mt-1 text-sm text-red-500">Judul wajib diisi, paling panjang 255 huruf.</p>
                    </div>
                    <div>
                        <label for="video-url" class="mb-1 block text-sm font-medium text-gray-700">Link video</label>
                        <Input id="video-url" v-model="form.url" placeholder="https://youtu.be/..." />
                        <p v-if="form.errors.url" class="mt-1 text-sm text-red-500">{{ form.errors.url }}</p>
                    </div>
                    <div>
                        <label for="video-url-audio" class="mb-1 block text-sm font-medium text-gray-700">Link audio (opsional)</label>
                        <Input id="video-url-audio" v-model="form.url_audio" />
                    </div>
                    <div>
                        <label for="video-synopsis" class="mb-1 block text-sm font-medium text-gray-700">Sinopsis (opsional)</label>
                        <textarea id="video-synopsis" v-model="form.synopsis" rows="4" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"></textarea>
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="outline" @click="isSubVideo ? backToList() : onOpenChange(false)">Batal</Button>
                    <Button type="submit" :disabled="form.processing" class="bg-[#5cb85c] hover:bg-[#4cae4c]">Simpan</Button>
                </div>
            </form>

            <template v-else-if="screen === 'subtitle'">
                <p v-if="!subtitleOf" class="py-4 text-sm text-gray-600">Isi link videonya dulu, baru subtitle bisa ditambahkan.</p>
                <template v-else>
                    <p v-if="saveError" class="text-sm text-red-500" role="alert">{{ saveError }}</p>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="text-sm text-gray-700">
                            <span v-if="isSubVideo" class="block font-medium">{{ subtitleOf.title }}</span>
                            {{ subtitleOf.subtitles_count ? `${subtitleOf.subtitles_count} baris subtitle` : 'Belum ada subtitle' }}
                        </p>
                        <a :href="`/video/subtitle/${subtitleOf.id}`" target="_blank" class="text-sm text-[#337ab7] hover:underline">Buka halaman lengkap (edit per baris)</a>
                    </div>
                    <form class="space-y-2 rounded border border-gray-200 p-3" @submit.prevent="upload">
                        <label for="video-srt" class="block text-sm font-medium text-gray-700">File SRT</label>
                        <input
                            id="video-srt"
                            ref="fileInput"
                            type="file"
                            accept=".srt,.txt"
                            class="block w-full text-sm text-gray-600 file:mr-3 file:rounded file:border-0 file:bg-blue-50 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-blue-700"
                            @change="srtForm.srt_file = ($event.target as HTMLInputElement).files?.[0] ?? null"
                        />
                        <p v-if="srtError" class="text-sm text-red-500" role="alert">File tidak bisa dibaca. Pakai file SRT yang benar, paling besar 10 MB. ({{ srtError }})</p>
                        <p v-if="subtitleOf.subtitles_count" class="text-xs text-amber-700">Isi file akan ditambahkan ke subtitle yang sudah ada. Untuk mengganti, hapus semua dulu.</p>
                        <div class="flex justify-end">
                            <Button type="submit" size="sm" :disabled="!srtForm.srt_file || srtForm.processing" class="bg-[#5cb85c] hover:bg-[#4cae4c]">
                                {{ srtForm.processing ? 'Mengunggah...' : 'Unggah' }}
                            </Button>
                        </div>
                    </form>
                    <div v-if="deletingSubtitles" class="flex flex-wrap items-center gap-2 rounded bg-red-50 px-3 py-2">
                        <span class="min-w-0 flex-1 text-sm text-red-700">Hapus {{ subtitleOf.subtitles_count }} baris subtitle? Tidak bisa dikembalikan.</span>
                        <Button size="sm" class="h-7 bg-[#d9534f] hover:bg-[#d43f3a]" :disabled="deleting" @click="destroy(`/video/subtitle/${subtitleOf.id}/all`)">Hapus</Button>
                        <Button size="sm" variant="outline" class="h-7" @click="deletingSubtitles = false">Batal</Button>
                    </div>
                    <div v-else class="flex justify-between gap-2">
                        <Button v-if="isSubVideo" size="sm" variant="outline" @click="subView = 'list'">Kembali</Button>
                        <Button v-if="subtitleOf.subtitles_count" size="sm" class="ml-auto bg-[#d9534f] hover:bg-[#d43f3a]" @click="deletingSubtitles = true">Hapus semua</Button>
                    </div>
                </template>
            </template>

            <template v-else>
                <p v-if="saveError" class="text-sm text-red-500" role="alert">{{ saveError }}</p>
                <div class="flex items-center justify-between gap-2">
                    <a :href="detailUrl" target="_blank" class="text-sm text-[#337ab7] hover:underline">Buka halaman lengkap (kelola grup dan urutan)</a>
                    <Button size="sm" class="bg-[#5cb85c] hover:bg-[#4cae4c]" @click="openSubForm(null)">
                        <Icon icon="mdi:plus" class="mr-1 h-4 w-4" />
                        Tambah sub-video
                    </Button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto rounded border border-gray-200">
                    <section v-for="group in groups" :key="group.id">
                        <h3 class="bg-gray-50 px-3 py-2 text-sm font-medium text-gray-700">{{ group.name }}</h3>
                        <ul>
                            <li v-for="child in group.videos" :key="child.id" class="flex items-center gap-2 border-t border-gray-100 px-3 py-2" :class="deletingId === child.id ? 'bg-red-50' : ''">
                                <template v-if="deletingId === child.id">
                                    <span class="min-w-0 flex-1 text-sm text-red-700">Hapus "{{ child.title }}"? Tidak bisa dikembalikan.</span>
                                    <Button size="sm" class="h-7 bg-[#d9534f] hover:bg-[#d43f3a]" :disabled="deleting" @click="destroy(`/video/sub-video-child/${child.id}`)">Hapus</Button>
                                    <Button size="sm" variant="outline" class="h-7" @click="deletingId = null">Batal</Button>
                                </template>
                                <template v-else>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm text-gray-700">{{ child.title }}</p>
                                        <p class="text-xs" :class="child.url ? 'text-gray-500' : 'text-red-700'">
                                            {{ child.url ? 'Link terisi' : 'Link kosong' }} · {{ child.subtitles_count ? `${child.subtitles_count} baris subtitle` : 'Subtitle kosong' }}
                                        </p>
                                    </div>
                                    <button type="button" :title="`Subtitle ${child.title}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#5cb85c] text-white hover:bg-[#4cae4c]" @click="openSubtitles(child)">
                                        <Icon icon="mdi:closed-caption" class="h-4 w-4" />
                                    </button>
                                    <button type="button" :title="`Edit ${child.title}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#f0ad4e] text-white hover:bg-[#eea236]" @click="openSubForm(child)">
                                        <Icon icon="mdi:pencil" class="h-4 w-4" />
                                    </button>
                                    <button type="button" :title="`Hapus ${child.title}`" class="flex h-7 w-7 shrink-0 items-center justify-center rounded bg-[#d9534f] text-white hover:bg-[#d43f3a]" @click="deletingId = child.id">
                                        <Icon icon="mdi:delete" class="h-4 w-4" />
                                    </button>
                                </template>
                            </li>
                        </ul>
                    </section>
                    <p v-if="groups.length === 0" class="px-3 py-8 text-center text-sm text-gray-500">Belum ada sub-video.</p>
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>
