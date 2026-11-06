<script setup>
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AuthLayout from '../../../Layouts/AuthLayout.vue';
import TextField from '../../../Components/TextField.vue';

const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });

function toggle() {
    useRecovery.value = !useRecovery.value;
    form.reset();
    form.clearErrors();
}

function submit() {
    form.transform((data) => (useRecovery.value ? { recovery_code: data.recovery_code } : { code: data.code }))
        .post('/admin/two-factor-challenge', { onFinish: () => form.reset() });
}
</script>

<template>
    <AuthLayout title="Two-factor code">
        <form class="space-y-4" @submit.prevent="submit">
            <template v-if="useRecovery">
                <p class="text-sm text-muted">Enter one of your recovery codes. Each code works once.</p>
                <TextField v-model="form.recovery_code" label="Recovery code" autocomplete="one-time-code" required autofocus :error="form.errors.recovery_code" />
            </template>
            <template v-else>
                <p class="text-sm text-muted">Open your authenticator app and enter the 6-digit code for Bayanihan Admin.</p>
                <TextField v-model="form.code" label="Code" inputmode="numeric" autocomplete="one-time-code" required autofocus :error="form.errors.code" />
            </template>
            <button
                type="submit"
                :disabled="form.processing"
                class="w-full rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Verify
            </button>
            <button type="button" class="text-sm text-brand underline" @click="toggle">
                {{ useRecovery ? 'Use the code from the app' : 'Use a recovery code instead' }}
            </button>
        </form>
    </AuthLayout>
</template>
