<script setup>
import { Head } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
</script>

<template>
    <Head title="Sign in" />
    <AdminLayout title="Sign in">
        <form class="space-y-4" @submit.prevent>
            <label class="block text-sm font-medium">
                Email
                <input
                    type="email"
                    disabled
                    class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 disabled:bg-gray-50"
                />
            </label>
            <label class="block text-sm font-medium">
                Password
                <input
                    type="password"
                    disabled
                    class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 disabled:bg-gray-50"
                />
            </label>
            <button
                type="submit"
                disabled
                class="w-full rounded-md bg-green-800 px-4 py-2 font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
                Sign in
            </button>
            <p class="text-sm text-gray-500">Sign-in opens once admin accounts exist.</p>
        </form>
    </AdminLayout>
</template>
