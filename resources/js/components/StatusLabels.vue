<script lang="ts">
export interface StatusLabel {
    text: string;
    /** "missing" is something that has to be filled in, "optional" may stay empty. */
    state: 'filled' | 'missing' | 'optional';
}
</script>

<script setup lang="ts">
defineProps<{ labels: StatusLabel[] }>();

const classes = {
    filled: 'rounded-full bg-green-100 px-2 py-0.5 font-medium text-green-800',
    missing: 'rounded-full bg-red-100 px-2 py-0.5 font-medium text-red-800',
    optional: 'text-gray-500',
};
</script>

<template>
    <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs whitespace-nowrap">
        <span v-for="label in labels" :key="label.text" :class="classes[label.state]">{{ label.text }}</span>
    </div>
</template>
