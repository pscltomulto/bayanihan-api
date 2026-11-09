<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { reasonLabel, tabs } from './labels.js';

const props = defineProps({
    tab: { type: String, required: true },
    items: { type: Array, required: true },
    more: { type: Boolean, default: false },
});

const held = computed(() => props.tab === 'held');
const columns = computed(() => [
    { key: 'oldest_at', label: held.value ? 'Posted' : 'First report' },
    { key: 'label', label: held.value ? 'Task' : 'Reported' },
    ...(held.value ? [] : [{ key: 'count', label: 'Open reports' }, { key: 'reasons', label: 'Reasons' }]),
    { key: 'action', label: '' },
]);

const subtitle = computed(() => `Oldest first · target 24 hours · ${props.items.length}${props.more ? '+' : ''} waiting`);
</script>

<template>
    <AdminLayout title="Reports & held tasks" :subtitle="subtitle">
        <nav class="mb-3 flex flex-wrap gap-1" aria-label="Report type">
            <Link
                v-for="item in tabs"
                :key="item.key"
                :href="`/admin/reports?tab=${item.key}`"
                class="rounded-md px-3 py-1 text-sm font-semibold"
                :class="tab === item.key ? 'bg-brand text-white' : 'border border-line bg-white hover:bg-brand-soft'"
            >{{ item.label }}</Link>
        </nav>
        <DataTable
            :columns="columns"
            :rows="items"
            row-key="target_ulid"
            :empty="held ? 'No held tasks.' : 'No open reports here.'"
            :row-class="(row) => (row.own_account ? 'bg-stone-50 text-muted' : '')"
        >
            <template #oldest_at="{ row }">
                <Badge v-if="row.overdue" tone="amber"><ManilaTime :value="row.oldest_at" /></Badge>
                <ManilaTime v-else :value="row.oldest_at" />
            </template>
            <template #label="{ row }">
                {{ row.label }}
                <span v-if="row.own_account" class="text-xs text-muted">(your account)</span>
            </template>
            <template #reasons="{ row }">
                <span class="flex flex-wrap gap-1">
                    <Badge v-for="reason in row.reasons" :key="reason">{{ reasonLabel(reason) }}</Badge>
                </span>
            </template>
            <template #action="{ row }">
                <Link
                    :href="`/admin/reports/${row.type}/${row.target_ulid}`"
                    class="rounded-md px-3 py-1 font-semibold"
                    :class="row.overdue ? 'bg-brand text-white' : 'border border-line hover:bg-brand-soft'"
                >Review</Link>
            </template>
        </DataTable>
        <p v-if="more" class="mt-2 text-sm text-muted">Showing the oldest {{ items.length }}. Clear these to see the rest.</p>
    </AdminLayout>
</template>
