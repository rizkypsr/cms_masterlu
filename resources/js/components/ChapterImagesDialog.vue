<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { ref, watch } from 'vue';
import ChapterImages from '@/components/ChapterImages.vue';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

const props = defineProps<{
    ownerType: 'book' | 'topics2';
    /** URL of the chapter's content page, which also answers with JSON. */
    contentUrl: string;
    chapter: { id: number; title: string } | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const images = ref<InstanceType<typeof ChapterImages>['$props']['images'] | null>(null);
const error = ref('');
const busy = ref(false);
const blocked = ref(false);

watch(open, async (isOpen) => {
    if (!isOpen || !props.chapter) return;

    const id = props.chapter.id;
    images.value = null;
    error.value = '';
    blocked.value = false;
    try {
        // Own query string, so the browser never shows this JSON for the page itself on "back".
        const { data } = await axios.get(props.contentUrl, { params: { json: 1 } });
        if (props.chapter?.id === id) images.value = data.images;
    } catch {
        if (props.chapter?.id === id) error.value = 'Gambar gagal dimuat. Tutup jendela ini, lalu coba lagi.';
    }
});

watch(busy, (isBusy) => {
    if (!isBusy) blocked.value = false;
});

// Closing mid-upload would hide the progress and any error.
const onOpenChange = (isOpen: boolean) => {
    if (!isOpen && busy.value) {
        blocked.value = true;
        return;
    }
    open.value = isOpen;
    if (!isOpen) router.reload({ only: ['imageCounts'] });
};
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle class="pr-6">Gambar · {{ chapter?.title }}</DialogTitle>
                <DialogDescription>Perubahan gambar langsung tersimpan.</DialogDescription>
            </DialogHeader>
            <p v-if="blocked" class="text-sm text-red-500" role="alert">Tunggu sampai semua gambar selesai diunggah.</p>
            <p v-if="error" class="text-sm text-red-500" role="alert">{{ error }}</p>
            <p v-else-if="!images" class="py-6 text-center text-sm text-gray-500">Memuat...</p>
            <ChapterImages v-else-if="chapter" :owner-type="ownerType" :chapter-id="chapter.id" :images="images" class="rounded border" @busy="busy = $event" />
        </DialogContent>
    </Dialog>
</template>
