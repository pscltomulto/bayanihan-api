<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { points } from '../Ledger/labels.js';

const props = defineProps({
    cash_outs: { type: Object, required: true },
    filter: { type: String, default: null },
    payments_live: { type: Boolean, required: true },
    can_retry: { type: Boolean, required: true },
});

const failedQueue = computed(() => props.filter === 'failed');

const tabs = [
    { key: null, label: 'All cash-outs' },
    { key: 'failed', label: 'Failed payouts' },
];

const columns = computed(() => [
    { key: 'created_at', label: 'Requested' },
    { key: 'user', label: 'User' },
    { key: 'points', label: 'Points' },
    { key: 'net_amount', label: 'Net payout' },
    { key: 'status', label: 'Status' },
    failedQueue.value ? { key: 'failure', label: 'Failure' } : { key: 'paid_at', label: 'Paid' },
    { key: 'action', label: '' },
]);

const statusTone = { requested: 'blue', processing: 'amber', paid: 'green', failed: 'red', reversed: 'grey' };
const manilaDay = new Intl.DateTimeFormat('en-CA', { timeZone: usePage().props.timezone });
const today = manilaDay.format(new Date());
const missedTarget = (row) => row.status === 'failed' && manilaDay.format(new Date(row.updated_at ?? row.created_at)) < today;
const subtitle = computed(() =>
    failedQueue.value
        ? `Failed payouts · oldest first · same-day target · ${props.cash_outs.data.length}${props.cash_outs.next ? '+' : ''} shown`
        : `Read-only · newest first · ${props.cash_outs.data.length}${props.cash_outs.next ? '+' : ''} shown`,
);
</script>

<template>
    <AdminLayout title="Cash-outs" :subtitle="subtitle">
        <div v-if="!payments_live" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm text-caution">
            Payments not live — payouts start with Phase 9. Rows here come from test data only.
        </div>
        <nav class="mb-3 flex flex-wrap gap-1" aria-label="Filter cash-outs">
            <Link
                v-for="tab in tabs"
                :key="tab.label"
                :href="tab.key ? `/admin/cash-outs?status=${tab.key}` : '/admin/cash-outs'"
                class="rounded-md px-3 py-1 text-sm font-semibold"
                :class="filter === tab.key ? 'bg-brand text-white' : 'border border-line bg-white hover:bg-brand-soft'"
            >{{ tab.label }}</Link>
        </nav>
        <DataTable :columns="columns" :rows="cash_outs.data" :empty="failedQueue ? 'No failed payouts.' : 'No cash-outs yet.'">
            <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
            <template #user="{ row }">
                <Link v-if="row.user" :href="`/admin/users/${row.user.ulid}`" class="hover:underline">{{ row.user.display_name ?? row.user.ulid }}</Link>
            </template>
            <template #points="{ row }">
                <span class="tabular-nums">{{ points.format(row.points) }}</span>
                <span class="block text-xs text-muted tabular-nums">fee {{ row.fee }}</span>
            </template>
            <template #net_amount="{ row }">
                <span class="tabular-nums">₱{{ points.format(row.net_amount) }}</span>
                <span class="block text-xs text-muted">{{ row.channel }}</span>
            </template>
            <template #status="{ row }">
                <Badge :tone="statusTone[row.status]">{{ row.status }}</Badge>
                <Badge v-if="missedTarget(row)" tone="red" class="ml-1">past same-day target</Badge>
            </template>
            <template #failure="{ row }">
                <span class="break-words">{{ row.failure_reason ?? '—' }}</span>
                <span class="block text-xs text-muted">{{ row.retry_count }} {{ row.retry_count === 1 ? 'retry' : 'retries' }} · failed <ManilaTime :value="row.updated_at" /></span>
            </template>
            <template #paid_at="{ row }"><ManilaTime :value="row.paid_at" /></template>
            <template #action="{ row }">
                <button
                    v-if="row.status === 'failed'"
                    type="button"
                    disabled
                    :title="can_retry ? '' : 'Retrying a payout ships with Phase 9'"
                    class="cursor-not-allowed rounded-md border border-line px-3 py-1 text-sm font-semibold whitespace-nowrap text-muted opacity-60"
                >Retry payout · Phase 9</button>
            </template>
        </DataTable>
        <Pager :prev="cash_outs.prev" :next="cash_outs.next" />
    </AdminLayout>
</template>
