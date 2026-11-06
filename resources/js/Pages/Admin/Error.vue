<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AdminLayout from '../../Layouts/AdminLayout.vue';

const props = defineProps({
    status: { type: Number, required: true },
    code: { type: String, required: true },
    message: { type: String, required: true },
});

const signedIn = computed(() => Boolean(usePage().props.auth?.staff));
const titles = { 403: 'Not allowed', 404: 'Not found', 410: 'Gone', 429: 'Slow down' };
const title = computed(() => titles[props.status] ?? 'Something went wrong');
</script>

<template>
    <AdminLayout v-if="signedIn" :title="title">
        <div class="max-w-lg rounded-lg border border-line bg-white p-4">
            <p>{{ message }}</p>
            <Link href="/admin" class="mt-3 inline-block text-sm font-semibold text-brand underline">Back to the dashboard</Link>
        </div>
    </AdminLayout>
    <div v-else class="mx-auto my-16 max-w-sm px-4 text-center">
        <Head :title="title" />
        <h1 class="text-lg font-semibold">{{ title }}</h1>
        <p class="mt-2 text-muted">{{ message }}</p>
        <Link href="/admin/login" class="mt-3 inline-block text-sm font-semibold text-brand underline">Sign in</Link>
    </div>
</template>
