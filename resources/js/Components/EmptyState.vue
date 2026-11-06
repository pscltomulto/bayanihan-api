<script setup>
defineProps({ message: { type: String, required: true } });
</script>

<template>
    <p class="rounded-lg border border-dashed border-line bg-white px-4 py-8 text-center text-sm text-muted">{{ message }}</p>
</template>
