<script setup>
defineProps({ title: { type: String, default: '' } });
</script>

<template>
    <div class="min-h-screen">
        <header class="bg-green-900 px-6 py-3.5 font-semibold text-white">Bayanihan Admin</header>
        <main class="mx-auto my-8 max-w-md rounded-lg bg-white p-6 shadow-sm">
            <h1 v-if="title" class="mb-4 text-xl font-semibold">{{ title }}</h1>
            <slot />
        </main>
    </div>
</template>
