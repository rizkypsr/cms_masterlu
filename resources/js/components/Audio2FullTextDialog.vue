<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';

interface PreviewSegment {
    caller: number;
    code: string;
    time: string;
    title: string;
    excerpt: string;
}

const props = defineProps<{
    episode: { id: number; title: string } | null;
    /** Caller of the episode's last segment; text without a caller line continues that group. */
    lastCaller: number;
}>();

const open = defineModel<boolean>('open', { required: true });

const callerLabel = (caller: number) => (caller === 0 ? 'Pembuka' : `Penelepon ${caller}`);

const fullForm = useForm({ text: '' });
const preview = ref<PreviewSegment[] | null>(null);
const previewLoading = ref(false);
const previewError = ref('');

watch(
    () => fullForm.text,
    () => {
        preview.value = null;
    },
);

const runPreview = async () => {
    previewLoading.value = true;
    previewError.value = '';
    try {
        const { data } = await axios.post('/audio2/transcript/preview', {
            text: fullForm.text,
            start_caller: props.lastCaller,
        });
        preview.value = data.segments;
    } catch {
        previewError.value = 'Pratinjau gagal. Pastikan teks tidak kosong.';
    } finally {
        previewLoading.value = false;
    }
};

const saveFull = () => {
    fullForm.post(`/audio2/episode/${props.episode?.id}/transcript`, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            reset();
        },
    });
};

const reset = () => {
    fullForm.reset();
    fullForm.clearErrors();
    preview.value = null;
    previewError.value = '';
};

// A draft survives closing the dialog, but must never carry over to another episode.
watch(() => props.episode?.id, reset);

watch(open, (isOpen) => {
    if (isOpen) {
        fullForm.clearErrors();
        preview.value = null;
        previewError.value = '';
    }
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="top-[5%] flex max-h-[90vh] translate-y-0 flex-col p-0 sm:max-w-6xl">
            <DialogHeader class="px-6 pt-6 pb-0">
                <div class="flex flex-wrap items-center justify-between gap-3 pr-8">
                    <DialogTitle>Input Semua (Teks Full) · {{ episode?.title }}</DialogTitle>
                    <!-- Actions sit up top so they stay next to the text, not below a long paste -->
                    <div class="flex items-center gap-2">
                        <Button type="button" variant="outline" size="sm" @click="open = false">Batal</Button>
                        <Button
                            type="button"
                            size="sm"
                            @click="saveFull"
                            :disabled="!preview || preview.length === 0 || fullForm.processing"
                            class="bg-[#5cb85c] hover:bg-[#4cae4c]"
                        >
                            Simpan {{ preview?.length ?? 0 }} Segmen
                        </Button>
                    </div>
                </div>
            </DialogHeader>

            <div class="flex-1 overflow-y-auto px-6 py-4">
                <div class="grid gap-4 lg:grid-cols-5">
                    <div class="flex flex-col gap-2 lg:col-span-2">
                        <div class="flex items-center justify-between gap-2">
                            <label class="text-sm font-medium text-gray-700">1. Tempel teks full</label>
                            <Button
                                type="button"
                                size="sm"
                                @click="runPreview"
                                :disabled="!fullForm.text.trim() || previewLoading"
                                class="bg-[#337ab7] hover:bg-[#286090]"
                            >
                                {{ previewLoading ? 'Memproses...' : 'Pratinjau' }}
                            </Button>
                        </div>
                        <p class="text-xs text-gray-500">
                            Format: baris kode + waktu (contoh <code>{{ episode?.title }} 01:09</code>), baris [judul], lalu isi. Baris
                            <code>Penelepon N.</code> memulai kelompok penelepon. Segmen ditambahkan di akhir daftar; tanpa baris penelepon, segmen ikut kelompok terakhir.
                        </p>
                        <textarea
                            v-model="fullForm.text"
                            rows="18"
                            class="w-full rounded-md border border-gray-300 p-3 font-mono text-xs leading-relaxed"
                            :placeholder="`${episode?.title} 00:00\n[Kata pembuka]\n\nMaster: ...\n\nPenelepon 1.\n\n${episode?.title} 01:09\n[Judul]\n\nPenelepon: ...`"
                        ></textarea>
                        <p v-if="fullForm.errors.text" class="text-sm text-red-500">{{ fullForm.errors.text }}</p>
                    </div>
                    <div class="flex min-w-0 flex-col gap-2 lg:col-span-3">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-medium text-gray-700">2. Pratinjau hasil pemecahan</span>
                            <span v-if="preview" class="rounded bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700">
                                {{ preview.length }} segmen · {{ new Set(preview.filter((p) => p.caller > 0).map((p) => p.caller)).size }} penelepon
                            </span>
                        </div>
                        <p v-if="previewError" class="text-sm text-red-500">{{ previewError }}</p>
                        <div class="overflow-auto rounded border border-gray-200">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 text-left text-xs font-medium text-gray-600">
                                    <tr>
                                        <th class="px-2 py-2">Penelepon</th>
                                        <th class="px-2 py-2">Kode</th>
                                        <th class="px-2 py-2">Waktu</th>
                                        <th class="min-w-[12rem] px-2 py-2">Judul</th>
                                        <th class="px-2 py-2">Isi (awal)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(p, i) in preview ?? []" :key="i" class="border-t border-gray-100 align-top">
                                        <td class="px-2 py-1.5 font-medium whitespace-nowrap">{{ callerLabel(p.caller) }}</td>
                                        <td class="px-2 py-1.5 whitespace-nowrap text-gray-600">{{ p.code }}</td>
                                        <td class="px-2 py-1.5 tabular-nums">{{ p.time }}</td>
                                        <td class="px-2 py-1.5">{{ p.title || '-' }}</td>
                                        <td class="max-w-[14rem] truncate px-2 py-1.5 text-gray-500">{{ p.excerpt || '-' }}</td>
                                    </tr>
                                    <tr v-if="!preview">
                                        <td colspan="5" class="px-2 py-8 text-center text-gray-500">Tempel teks lalu klik Pratinjau.</td>
                                    </tr>
                                    <tr v-else-if="preview.length === 0">
                                        <td colspan="5" class="px-2 py-8 text-center text-red-500">Tidak ada segmen terbaca. Periksa baris kode + waktu.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
