<script setup>
import { Head } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
</script>

<template>
    <Head title="Sign in" />
    <AdminLayout title="Sign in">
        <form @submit.prevent>
            <label class="field">
                Email
                <input type="email" disabled />
            </label>
            <label class="field">
                Password
                <input type="password" disabled />
            </label>
            <button type="submit" disabled>Sign in</button>
            <p class="note">Sign-in opens once admin accounts exist.</p>
        </form>
    </AdminLayout>
</template>
