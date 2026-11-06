<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import AuthLayout from '../../../Layouts/AuthLayout.vue';
import TextField from '../../../Components/TextField.vue';

defineProps({
    password_confirmed: { type: Boolean, required: true },
    enabled: { type: Boolean, required: true },
    confirmed: { type: Boolean, required: true },
    qr_code: { type: String, default: null },
    setup_key: { type: String, default: null },
    recovery_codes: { type: Array, default: null },
});

const passwordForm = useForm({ password: '' });
const enableForm = useForm({});
const confirmForm = useForm({ code: '' });

function confirmPassword() {
    passwordForm.post('/admin/user/confirm-password', { preserveScroll: true, onFinish: () => passwordForm.reset() });
}

function enable() {
    enableForm.post('/admin/user/two-factor-authentication', { preserveScroll: true });
}

function confirmCode() {
    confirmForm.post('/admin/user/confirmed-two-factor-authentication', {
        errorBag: 'confirmTwoFactorAuthentication',
        preserveScroll: true,
        onFinish: () => confirmForm.reset(),
    });
}

function signOut() {
    router.post('/admin/logout');
}

const primary = 'w-full rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand/90 disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
    <AuthLayout title="Set up two-factor">
        <div class="space-y-4">
            <template v-if="confirmed">
                <p class="text-sm text-muted">Two-factor sign-in is on for your account.</p>
                <div v-if="recovery_codes">
                    <p class="text-sm font-medium">Save these recovery codes now. They are shown only once; each works one time.</p>
                    <ul class="mt-2 grid grid-cols-2 gap-1 rounded-md bg-canvas p-3 font-mono text-sm">
                        <li v-for="code in recovery_codes" :key="code">{{ code }}</li>
                    </ul>
                </div>
                <Link href="/admin" :class="[primary, 'block text-center']">Continue to the console</Link>
            </template>

            <form v-else-if="!password_confirmed" class="space-y-4" @submit.prevent="confirmPassword">
                <p class="text-sm text-muted">Required before you can use the console. Start by entering your password again.</p>
                <TextField v-model="passwordForm.password" label="Password" type="password" autocomplete="current-password" required autofocus :error="passwordForm.errors.password" />
                <button type="submit" :disabled="passwordForm.processing" :class="primary">Continue</button>
            </form>

            <form v-else-if="!enabled" class="space-y-4" @submit.prevent="enable">
                <p class="text-sm text-muted">You need an authenticator app (Google Authenticator, Authy, 1Password and similar) on your phone.</p>
                <button type="submit" :disabled="enableForm.processing" :class="primary">Show my QR code</button>
            </form>

            <form v-else class="space-y-4" @submit.prevent="confirmCode">
                <p class="text-sm text-muted">Scan this code with your authenticator app, then enter the 6-digit code it shows.</p>
                <img v-if="qr_code" :src="qr_code" alt="QR code for your authenticator app" class="mx-auto size-48 rounded-md border-8 border-white outline outline-1 outline-line" />
                <p v-if="setup_key" class="text-center text-sm text-muted">
                    Or type the key: <code class="rounded bg-canvas px-1.5 py-0.5 font-mono text-ink">{{ setup_key }}</code>
                </p>
                <TextField v-model="confirmForm.code" label="Code from the app" inputmode="numeric" autocomplete="one-time-code" required :error="confirmForm.errors.code" />
                <button type="submit" :disabled="confirmForm.processing" :class="primary">Confirm</button>
            </form>

            <button type="button" class="text-sm text-muted underline" @click="signOut">Sign out</button>
        </div>
    </AuthLayout>
</template>
