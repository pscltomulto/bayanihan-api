<script setup>
defineOptions({ inheritAttrs: false });

defineProps({
    label: { type: String, required: true },
    error: { type: String, default: null },
});

const model = defineModel({ type: String, default: '' });
</script>

<template>
    <label class="block text-sm text-muted">
        {{ label }}
        <input
            v-model="model"
            v-bind="$attrs"
            class="mt-1 block w-full rounded-md border border-line bg-white px-3 py-2 text-ink focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand"
            :aria-invalid="error ? 'true' : undefined"
        />
        <span v-if="error" class="mt-1 block text-sm text-danger">{{ error }}</span>
    </label>
</template>
