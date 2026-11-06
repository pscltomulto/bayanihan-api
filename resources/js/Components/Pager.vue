<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    prev: { type: String, default: null },
    next: { type: String, default: null },
});
</script>

<template>
    <nav v-if="prev || next" class="mt-3 flex justify-end gap-2 text-sm" aria-label="Pages">
        <Link v-if="prev" :href="prev" preserve-scroll class="rounded-md border border-line bg-white px-3 py-1.5 font-semibold">Newer</Link>
        <Link v-if="next" :href="next" preserve-scroll class="rounded-md border border-line bg-white px-3 py-1.5 font-semibold">Older</Link>
    </nav>
</template>
