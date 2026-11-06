<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();
const flash = computed(() => page.props.flash ?? {});
</script>

<template>
    <div v-if="flash.error || flash.success" role="status">
        <p v-if="flash.error" class="rounded-md bg-danger-soft px-3 py-2 text-sm text-danger">{{ flash.error.message }}</p>
        <p v-else class="rounded-md bg-brand-soft px-3 py-2 text-sm text-brand">{{ flash.success }}</p>
    </div>
</template>
