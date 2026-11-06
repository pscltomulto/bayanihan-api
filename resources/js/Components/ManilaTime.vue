<script setup>
import { computed } from 'vue';

const props = defineProps({
    value: { type: String, default: null },
    dateOnly: { type: Boolean, default: false },
});

const formatted = computed(() => {
    if (!props.value) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila',
        dateStyle: 'medium',
        ...(props.dateOnly ? {} : { timeStyle: 'short' }),
    }).format(new Date(props.value));
});
</script>

<template>
    <time v-if="value" :datetime="value" :title="`${value} UTC`">{{ formatted }}</time>
    <span v-else>—</span>
</template>
