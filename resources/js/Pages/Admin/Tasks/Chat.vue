<script setup>
import { Link } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';

defineProps({
    task: { type: Object, required: true },
    messages: { type: Array, required: true },
});

const sideClass = { poster: 'border-line bg-white', worker: 'border-line bg-brand-soft/40', system: 'border-dashed border-line bg-canvas text-muted' };
</script>

<template>
    <AdminLayout :title="`Chat — ${task.title}`" subtitle="Viewing this page is logged.">
        <div class="mx-auto max-w-3xl space-y-4">
            <Link :href="`/admin/tasks/${task.ulid}`" class="text-sm text-muted hover:underline">Back to the task</Link>

            <p v-if="messages.length === 0" class="rounded-lg border border-line bg-white p-4 text-sm text-muted">No messages.</p>

            <ol v-else class="space-y-2">
                <li v-for="message in messages" :key="message.ulid" class="rounded-md border px-3 py-2 text-sm" :class="sideClass[message.side]">
                    <p class="flex flex-wrap items-center gap-2 text-xs text-muted">
                        <span class="font-semibold">{{ message.side }}</span>
                        <span v-if="message.side === 'worker' && message.pairing">({{ message.pairing }})</span>
                        <ManilaTime :value="message.created_at" />
                        <Badge v-if="message.flagged" tone="amber">flagged</Badge>
                    </p>
                    <p class="mt-0.5 whitespace-pre-line">{{ message.image ? '(photo)' : message.body }}</p>
                </li>
            </ol>
        </div>
    </AdminLayout>
</template>
