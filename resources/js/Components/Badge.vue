<script setup>
const props = defineProps({ tone: { type: String, default: 'grey' } });

const tones = {
    grey: 'bg-stone-200/70 text-stone-700',
    green: 'bg-brand-soft text-brand',
    red: 'bg-danger-soft text-danger',
    amber: 'bg-caution-soft text-caution',
    blue: 'bg-info-soft text-info',
};
</script>

<template>
    <span class="inline-block rounded-full px-2 py-px text-xs font-semibold whitespace-nowrap" :class="tones[props.tone] ?? tones.grey"><slot /></span>
</template>
