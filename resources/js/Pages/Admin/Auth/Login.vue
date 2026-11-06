<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthLayout from '../../../Layouts/AuthLayout.vue';
import TextField from '../../../Components/TextField.vue';

const form = useForm({ email: '', password: '' });

function submit() {
    form.post('/admin/login', { onFinish: () => form.reset('password') });
}
</script>

<template>
    <AuthLayout title="Sign in">
        <p class="mb-4 text-sm text-muted">Staff only. App accounts cannot sign in here.</p>
        <form class="space-y-4" @submit.prevent="submit">
            <TextField v-model="form.email" label="Email" type="email" autocomplete="username" required autofocus :error="form.errors.email" />
            <TextField v-model="form.password" label="Password" type="password" autocomplete="current-password" required :error="form.errors.password" />
            <button
                type="submit"
                :disabled="form.processing"
                class="w-full rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Sign in
            </button>
            <p class="text-xs text-muted">Five tries a minute. Signed out after 30 minutes without activity.</p>
        </form>
    </AuthLayout>
</template>
