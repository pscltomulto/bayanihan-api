<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { points } from '../Ledger/labels.js';

const props = defineProps({
    cash_ins: { type: Object, required: true },
    filter: { type: String, default: null },
    payments_live: { type: Boolean, required: true },
    payments_fake: { type: Boolean, required: true },
});

const tabs = [
    { key: null, label: 'All' },
    { key: 'paid', label: 'Paid' },
    { key: 'pending', label: 'Pending' },
    { key: 'failed', label: 'Failed' },
    { key: 'expired', label: 'Expired' },
];

const columns = [
    { key: 'created_at', label: 'Started' },
    { key: 'user', label: 'User' },
    { key: 'points', label: 'Points' },
    { key: 'charged', label: 'Charged' },
    { key: 'channel', label: 'Channel' },
    { key: 'status', label: 'Status' },
    { key: 'webhooks', label: 'Provider events' },
    { key: 'paid_at', label: 'Paid' },
];

const statusTone = { pending: 'amber', paid: 'green', failed: 'red', expired: 'grey' };
const errorLabel = {
    amount_mismatch: 'amount does not match the cash-in',
    unknown_ref: 'no cash-in with this ref',
    processing_error: 'gave up after repeated errors',
};
const centavos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const subtitle = computed(() => `Read-only · newest first · ${props.cash_ins.data.length}${props.cash_ins.next ? '+' : ''} shown`);
</script>

<template>
    <AdminLayout title="Cash-ins" :subtitle="subtitle">
        <div v-if="payments_fake" class="mb-4 rounded-md bg-danger-soft px-3 py-2 text-sm font-semibold text-danger">
            FAKE PROVIDER — test money. No real payment reaches these cash-ins.
        </div>
        <div v-if="!payments_live" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm text-caution">
            Payments not live — no provider is connected. Rows here come from test data only.
        </div>
        <nav class="mb-3 flex flex-wrap gap-1" aria-label="Filter cash-ins">
            <Link
                v-for="tab in tabs"
                :key="tab.label"
                :href="tab.key ? `/admin/cash-ins?status=${tab.key}` : '/admin/cash-ins'"
                class="rounded-md px-3 py-1 text-sm font-semibold"
                :class="filter === tab.key ? 'bg-brand text-white' : 'border border-line bg-white hover:bg-brand-soft'"
            >{{ tab.label }}</Link>
        </nav>
        <DataTable :columns="columns" :rows="cash_ins.data" :empty="filter ? `No ${filter} cash-ins.` : 'No cash-ins yet.'">
            <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
            <template #user="{ row }">
                <Link v-if="row.user" :href="`/admin/users/${row.user.ulid}`" class="hover:underline">{{ row.user.display_name ?? row.user.ulid }}</Link>
            </template>
            <template #points="{ row }"><span class="tabular-nums">{{ points.format(row.points) }}</span></template>
            <template #charged="{ row }"><span class="tabular-nums">{{ centavos.format(row.amount_charged_centavos / 100) }}</span></template>
            <template #channel="{ row }">
                {{ row.channel }} <span class="text-xs text-muted">via {{ row.provider }}</span>
                <span v-if="row.provider_ref" class="block font-mono text-xs break-all text-muted">{{ row.provider_ref }}</span>
            </template>
            <template #status="{ row }">
                <Badge :tone="statusTone[row.status]">{{ row.status }}</Badge>
                <span v-if="row.failure_reason" class="block text-xs text-muted">{{ row.failure_reason }}</span>
            </template>
            <template #webhooks="{ row }">
                <ul v-if="row.webhooks.length > 0" class="flex flex-col gap-1 text-xs">
                    <li v-for="(event, index) in row.webhooks" :key="index" class="flex flex-wrap items-center gap-1">
                        <span class="font-mono">{{ event.event_type }}</span>
                        <Badge v-if="event.error" tone="red">{{ errorLabel[event.error] ?? event.error }}</Badge>
                        <Badge v-else-if="!event.processed_at" tone="amber">waiting</Badge>
                        <span class="text-muted"><ManilaTime :value="event.created_at" /></span>
                    </li>
                </ul>
                <span v-else class="text-xs text-muted">—</span>
            </template>
            <template #paid_at="{ row }"><ManilaTime :value="row.paid_at" /></template>
        </DataTable>
        <Pager :prev="cash_ins.prev" :next="cash_ins.next" />
    </AdminLayout>
</template>
