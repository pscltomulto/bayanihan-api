<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthLayout from '../../../Layouts/AuthLayout.vue';
import TextField from '../../../Components/TextField.vue';

const form = useForm({ password: '' });

function submit() {
    form.post('/admin/user/confirm-password', { onFinish: () => form.reset() });
}
</script>

<template>
    <AuthLayout title="Confirm your password">
        <form class="space-y-4" @submit.prevent="submit">
            <p class="text-sm text-muted">Enter your password again to continue.</p>
            <TextField v-model="form.password" label="Password" type="password" autocomplete="current-password" required autofocus :error="form.errors.password" />
            <button
                type="submit"
                :disabled="form.processing"
                class="w-full rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Confirm
            </button>
        </form>
    </AuthLayout>
</template>
