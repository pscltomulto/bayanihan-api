<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    open: { type: Boolean, required: true },
    title: { type: String, required: true },
    confirmLabel: { type: String, default: 'Confirm' },
    danger: { type: Boolean, default: false },
    reasonLabel: { type: String, default: 'Reason' },
    reasonRequired: { type: Boolean, default: false },
    withReason: { type: Boolean, default: true },
    processing: { type: Boolean, default: false },
    error: { type: String, default: null },
});

const emit = defineEmits(['confirm', 'cancel']);
const dialog = ref(null);
const reason = ref('');

watch(
    () => props.open,
    (open) => {
        if (open) {
            reason.value = '';
            dialog.value?.showModal();
        } else {
            dialog.value?.close();
        }
    },
);

function confirm() {
    if (props.withReason && props.reasonRequired && reason.value.trim() === '') {
        return;
    }

    emit('confirm', reason.value.trim());
}
</script>

<template>
    <dialog ref="dialog" class="m-auto w-full max-w-md rounded-xl border-2 border-brand p-0 backdrop:bg-black/30" @cancel.prevent="emit('cancel')">
        <form class="space-y-3 p-4" @submit.prevent="confirm">
            <h2 class="font-semibold">{{ title }}</h2>
            <slot />
            <label v-if="withReason" class="block text-sm text-muted">
                {{ reasonLabel }}<span v-if="!reasonRequired"> (optional)</span>
                <textarea
                    v-model="reason"
                    rows="3"
                    :required="reasonRequired"
                    class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                />
            </label>
            <p v-if="error" class="text-sm text-danger">{{ error }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-md border border-line bg-white px-3 py-1.5 text-sm font-semibold" @click="emit('cancel')">Cancel</button>
                <button
                    type="submit"
                    :disabled="processing"
                    class="rounded-md px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50"
                    :class="danger ? 'bg-danger' : 'bg-brand'"
                >{{ confirmLabel }}</button>
            </div>
        </form>
    </dialog>
</template>
