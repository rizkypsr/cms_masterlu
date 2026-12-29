<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    contentCount: number;
    imageCount: number;
    /** What the chapter links to, e.g. "YouTube"; null without a link. */
    video: string | null;
}>();

const optional = computed(() => [
    { filled: props.imageCount > 0, text: props.imageCount > 0 ? `${props.imageCount} gambar` : 'Gambar kosong' },
    { filled: !!props.video, text: props.video ?? 'Video kosong' },
]);
</script>

<template>
    <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs whitespace-nowrap">
        <span v-if="contentCount" class="rounded-full bg-green-100 px-2 py-0.5 font-medium text-green-800">{{ contentCount }} halaman</span>
        <span v-else class="rounded-full bg-red-100 px-2 py-0.5 font-medium text-red-800">Isi kosong</span>
        <span v-for="item in optional" :key="item.text" :class="item.filled ? 'rounded-full bg-green-100 px-2 py-0.5 font-medium text-green-800' : 'text-gray-500'">
            {{ item.text }}
        </span>
    </div>
</template>
