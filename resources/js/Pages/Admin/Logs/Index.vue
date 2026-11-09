<script setup>
import { computed, reactive } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { logActionLabel } from '../Users/labels.js';

const props = defineProps({
    logs: { type: Object, required: true },
    filters: { type: Object, required: true },
    options: { type: Object, required: true },
    sees_all: { type: Boolean, required: true },
});

const form = reactive({
    staff: props.filters.staff ?? '',
    action: props.filters.action ?? '',
    subject_type: props.filters.subject_type ?? '',
    subject: props.filters.subject ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

function search() {
    const query = Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '' && value !== null));

    router.get('/admin/logs', query, { preserveState: true, preserveScroll: true });
}

const subjectPages = {
    user: (ulid) => `/admin/users/${ulid}`,
    task: (ulid) => `/admin/tasks/${ulid}`,
    dispute: (ulid) => `/admin/disputes/${ulid}`,
    verification: (ulid) => `/admin/verifications/${ulid}`,
};

function subjectHref(row) {
    return row.subject_ulid && subjectPages[row.subject_type] ? subjectPages[row.subject_type](row.subject_ulid) : null;
}

function show(value) {
    if (value === null || value === undefined) {
        return '—';
    }

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

function changes(row) {
    const keys = [...new Set([...Object.keys(row.before ?? {}), ...Object.keys(row.after ?? {})])];

    return keys.map((key) => ({ key, before: show(row.before?.[key]), after: show(row.after?.[key]) }));
}

const columns = [
    { key: 'created_at', label: 'When' },
    { key: 'staff', label: 'Staff' },
    { key: 'action', label: 'Action' },
    { key: 'subject', label: 'Subject' },
    { key: 'changes', label: 'Change' },
    { key: 'reason', label: 'Reason' },
];

const subtitle = computed(() => `${props.sees_all ? 'Every staff action' : 'Your actions only'} · newest first · ${props.logs.data.length}${props.logs.next ? '+' : ''} shown`);
</script>

<template>
    <AdminLayout title="Audit log" :subtitle="subtitle">
        <form class="mb-3 flex flex-wrap items-end gap-2 rounded-lg border border-line bg-white p-3" role="search" @submit.prevent="search">
            <label v-if="sees_all" class="block text-sm text-muted">
                Staff
                <select v-model="form.staff" class="mt-1 block rounded-md border border-line bg-white px-3 py-2 text-ink">
                    <option value="">Anyone</option>
                    <option v-for="member in options.staff" :key="member.id" :value="member.id">{{ member.name }}</option>
                </select>
            </label>
            <label class="block text-sm text-muted">
                Action
                <select v-model="form.action" class="mt-1 block rounded-md border border-line bg-white px-3 py-2 text-ink">
                    <option value="">Any</option>
                    <option v-for="action in options.actions" :key="action" :value="action">{{ logActionLabel(action) }}</option>
                </select>
            </label>
            <label class="block text-sm text-muted">
                Subject type
                <select v-model="form.subject_type" class="mt-1 block rounded-md border border-line bg-white px-3 py-2 text-ink">
                    <option value="">Any</option>
                    <option v-for="type in options.subject_types" :key="type" :value="type">{{ type.replaceAll('_', ' ') }}</option>
                </select>
            </label>
            <label class="block min-w-56 flex-1 text-sm text-muted">
                Subject ulid
                <input
                    v-model="form.subject"
                    type="search"
                    :disabled="form.subject_type === ''"
                    class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-ink focus:border-brand focus:outline-none disabled:bg-stone-50"
                />
            </label>
            <label class="block text-sm text-muted">
                From (Manila)
                <input v-model="form.from" type="date" class="mt-1 block rounded-md border border-line px-3 py-2 text-ink" />
            </label>
            <label class="block text-sm text-muted">
                To (Manila)
                <input v-model="form.to" type="date" class="mt-1 block rounded-md border border-line px-3 py-2 text-ink" />
            </label>
            <button type="submit" class="rounded-md bg-brand px-3 py-2 text-sm font-semibold text-white">Filter</button>
        </form>

        <DataTable :columns="columns" :rows="logs.data" row-key="id" empty="No log rows match.">
            <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
            <template #staff="{ row }">
                <span class="whitespace-nowrap">{{ row.staff ?? 'Former staff' }}</span>
                <span class="block text-xs text-muted">{{ row.role }}</span>
            </template>
            <template #action="{ row }">
                <Badge>{{ logActionLabel(row.action) }}</Badge>
                <span v-if="row.amount !== null" class="mt-1 block text-xs tabular-nums text-muted">₱{{ row.amount }}</span>
                <span v-if="row.second_approval" class="block text-xs text-muted">second approval</span>
            </template>
            <template #subject="{ row }">
                <span class="text-xs text-muted">{{ row.subject_type.replaceAll('_', ' ') }}</span>
                <Link v-if="subjectHref(row)" :href="subjectHref(row)" class="block font-mono text-xs text-brand hover:underline">{{ row.subject_ulid }}</Link>
                <span v-else-if="row.subject_ulid" class="block font-mono text-xs">{{ row.subject_ulid }}</span>
            </template>
            <template #changes="{ row }">
                <ul v-if="row.before || row.after" class="space-y-0.5 text-xs">
                    <li v-for="change in changes(row)" :key="change.key">
                        <span class="text-muted">{{ change.key }}:</span>
                        <span class="line-through decoration-stone-400">{{ change.before }}</span>
                        →
                        <span class="font-semibold">{{ change.after }}</span>
                    </li>
                </ul>
                <span v-else class="text-xs text-muted">—</span>
            </template>
            <template #reason="{ row }"><span class="whitespace-pre-line break-words">{{ row.reason }}</span></template>
        </DataTable>
        <Pager :prev="logs.prev" :next="logs.next" />
    </AdminLayout>
</template>
