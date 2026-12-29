<script setup lang="ts">
import { Icon } from '@iconify/vue';

defineProps<{
    contentCount: number;
    imageCount: number;
    videoIcon: string;
    videoTitle: string;
}>();

defineEmits<{ content: []; images: []; video: []; edit: []; delete: [] }>();

const button = 'flex h-7 w-7 items-center justify-center rounded text-white';
</script>

<template>
    <div class="ml-4 flex shrink-0 items-center gap-2">
        <button type="button" :class="[button, 'bg-[#337ab7] hover:bg-[#286090]']" :title="`Isi artikel (${contentCount} halaman)`" @click="$emit('content')">
            <Icon icon="mdi:text-box-edit-outline" class="h-4 w-4" />
        </button>
        <button type="button" :class="[button, 'bg-[#5cb85c] hover:bg-[#4cae4c]']" :title="`Gambar (${imageCount})`" @click="$emit('images')">
            <Icon icon="mdi:image-plus" class="h-4 w-4" />
        </button>
        <button type="button" :class="[button, 'bg-[#9b59b6] hover:bg-[#8e44ad]']" :title="videoTitle" @click="$emit('video')">
            <Icon :icon="videoIcon" class="h-4 w-4" />
        </button>
        <button type="button" :class="[button, 'bg-[#f0ad4e] hover:bg-[#eea236]']" title="Edit bab" @click="$emit('edit')">
            <Icon icon="mdi:pencil" class="h-4 w-4" />
        </button>
        <button type="button" :class="[button, 'bg-[#d9534f] hover:bg-[#d43f3a]']" title="Hapus bab" @click="$emit('delete')">
            <Icon icon="mdi:delete" class="h-4 w-4" />
        </button>
    </div>
</template>
