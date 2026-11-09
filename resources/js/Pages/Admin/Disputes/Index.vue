<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { outcomeLabel, reasonLabel, statusLabel } from './labels.js';

const props = defineProps({
    disputes: { type: Object, required: true },
    filter: { type: String, default: null },
});

const tabs = [
    { key: null, label: 'Unresolved' },
    { key: 'open', label: 'Ready to rule' },
    { key: 'awaiting', label: 'Awaiting answer' },
    { key: 'resolved', label: 'Resolved' },
];

const columns = [
    { key: 'decision_due_at', label: 'Decision due' },
    { key: 'task_title', label: 'Task' },
    { key: 'reason', label: 'Reason' },
    { key: 'points', label: 'Points' },
    { key: 'status', label: 'Status' },
    { key: 'action', label: '' },
];

const statusTone = { awaiting_response: 'amber', open: 'blue', resolved: 'green' };
const subtitle = computed(() => `Due first on top · ${props.disputes.data.length}${props.disputes.next ? '+' : ''} shown`);
</script>

<template>
    <AdminLayout title="Disputes" :subtitle="subtitle">
        <nav class="mb-3 flex flex-wrap gap-1" aria-label="Filter disputes">
            <Link
                v-for="tab in tabs"
                :key="tab.label"
                :href="tab.key ? `/admin/disputes?status=${tab.key}` : '/admin/disputes'"
                class="rounded-md px-3 py-1 text-sm font-semibold"
                :class="filter === tab.key ? 'bg-brand text-white' : 'border border-line bg-white hover:bg-brand-soft'"
            >{{ tab.label }}</Link>
        </nav>
        <DataTable
            :columns="columns"
            :rows="disputes.data"
            empty="No disputes here."
            :row-class="(row) => (row.own_account ? 'bg-stone-50 text-muted' : '')"
        >
            <template #decision_due_at="{ row }">
                <Badge v-if="row.overdue" tone="red"><ManilaTime :value="row.decision_due_at" /></Badge>
                <ManilaTime v-else :value="row.decision_due_at" />
            </template>
            <template #task_title="{ row }">
                {{ row.task_title }}
                <span v-if="row.own_account" class="text-xs text-muted">(your account)</span>
            </template>
            <template #reason="{ row }">{{ reasonLabel(row.reason) }}</template>
            <template #status="{ row }">
                <Badge :tone="statusTone[row.status]">{{ row.outcome ? outcomeLabel(row.outcome) : statusLabel(row.status) }}</Badge>
            </template>
            <template #action="{ row }">
                <Link
                    :href="`/admin/disputes/${row.ulid}`"
                    class="rounded-md px-3 py-1 font-semibold"
                    :class="row.overdue ? 'bg-brand text-white' : 'border border-line hover:bg-brand-soft'"
                >Open</Link>
            </template>
        </DataTable>
        <Pager :prev="disputes.prev" :next="disputes.next" />
    </AdminLayout>
</template>
