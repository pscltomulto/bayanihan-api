<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();
const password = computed(() => page.props.flash?.temporary_password ?? null);
</script>

<template>
    <div v-if="password" class="mb-4 rounded-lg border border-caution bg-caution-soft p-4">
        <p class="text-sm font-semibold text-caution">Temporary password — shown only now</p>
        <p class="mt-2 select-all rounded-md bg-white px-3 py-2 font-mono text-lg tracking-wide text-ink">{{ password }}</p>
        <p class="mt-2 text-sm text-muted">Hand it over in person or by a private message. They must change it at their first sign-in, then set up two-factor authentication.</p>
    </div>
</template>
