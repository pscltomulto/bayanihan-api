<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({ title: { type: String, required: true } });
</script>

<template>
    <Head :title="title" />
    <div class="min-h-screen">
        <header class="bg-brand px-4 py-2.5 font-bold tracking-wide text-white sm:px-6">Bayanihan Admin</header>
        <main class="mx-auto my-10 w-full max-w-sm px-4">
            <div class="rounded-xl border border-line bg-white p-6">
                <h1 class="mb-1 text-lg font-semibold">{{ title }}</h1>
                <slot />
            </div>
        </main>
    </div>
</template>
