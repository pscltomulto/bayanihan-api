<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

const props = defineProps({
    value: { type: String, default: null },
    dateOnly: { type: Boolean, default: false },
});

const page = usePage();

const formatted = computed(() => {
    if (!props.value) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-PH', {
        timeZone: page.props.timezone,
        dateStyle: 'medium',
        ...(props.dateOnly ? {} : { timeStyle: 'short' }),
    }).format(new Date(props.value));
});
</script>

<template>
    <time v-if="value" :datetime="value" :title="`${value} UTC`">{{ formatted }}</time>
    <span v-else>—</span>
</template>
