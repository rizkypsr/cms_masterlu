<script setup lang="ts">
import { computed } from 'vue';
import StatusLabels, { type StatusLabel } from '@/components/StatusLabels.vue';

const props = defineProps<{
    contentCount: number;
    imageCount: number;
    /** What the chapter links to, e.g. "YouTube"; null without a link. */
    video: string | null;
}>();

const labels = computed<StatusLabel[]>(() => [
    props.contentCount ? { text: `${props.contentCount} halaman`, state: 'filled' } : { text: 'Isi kosong', state: 'missing' },
    props.imageCount ? { text: `${props.imageCount} gambar`, state: 'filled' } : { text: 'Gambar kosong', state: 'optional' },
    props.video ? { text: props.video, state: 'filled' } : { text: 'Video kosong', state: 'optional' },
]);
</script>

<template>
    <StatusLabels :labels="labels" />
</template>
