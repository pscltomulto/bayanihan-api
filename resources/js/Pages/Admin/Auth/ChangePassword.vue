<script setup>
import { router, useForm } from '@inertiajs/vue3';
import AuthLayout from '../../../Layouts/AuthLayout.vue';
import TextField from '../../../Components/TextField.vue';

const props = defineProps({
    required: { type: Boolean, required: true },
    min_length: { type: Number, required: true },
});

const form = useForm({ current_password: '', password: '', password_confirmation: '' });

function submit() {
    form.post('/admin/password/change', { onFinish: () => form.reset() });
}

function signOut() {
    router.post('/admin/logout');
}
</script>

<template>
    <AuthLayout title="Choose your password">
        <form class="space-y-4" @submit.prevent="submit">
            <p v-if="props.required" class="text-sm text-muted">You signed in with a temporary password. Choose your own before you continue.</p>
            <TextField v-model="form.current_password" label="Current password" type="password" autocomplete="current-password" required autofocus :error="form.errors.current_password" />
            <TextField v-model="form.password" :label="`New password (at least ${props.min_length} characters)`" type="password" autocomplete="new-password" :minlength="props.min_length" maxlength="72" required :error="form.errors.password" />
            <TextField v-model="form.password_confirmation" label="New password again" type="password" autocomplete="new-password" required />
            <button
                type="submit"
                :disabled="form.processing"
                class="w-full rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Save password
            </button>
        </form>
        <button type="button" class="mt-4 text-sm text-muted underline" @click="signOut">Sign out</button>
    </AuthLayout>
</template>
