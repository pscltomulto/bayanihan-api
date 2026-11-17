<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';

const props = defineProps({
    day: { type: String, required: true },
    yesterday: { type: String, required: true },
    provider: { type: String, default: null },
    payments_live: { type: Boolean, required: true },
    payments_fake: { type: Boolean, required: true },
    totals: { type: Object, required: true },
    mismatches: { type: Array, required: true },
    webhook_problems: { type: Array, required: true },
});

const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (centavos) => (centavos === null ? '—' : pesos.format(centavos / 100));

const picked = ref(props.day);
function show() {
    if (picked.value) {
        router.get('/admin/settlements', { day: picked.value }, { preserveScroll: true });
    }
}

const kinds = [
    { key: 'cash_in', label: 'Cash-ins' },
    { key: 'payout', label: 'Payouts' },
];
const problemLabel = {
    missing_on_provider: "Missing on the provider's report",
    missing_on_ours: 'Missing on our side',
    amount_differs: 'Amount differs',
    no_ref: 'Paid on our side with no provider ref (our id shown)',
};
const mismatchColumns = [
    { key: 'kind', label: 'Kind' },
    { key: 'ref', label: 'Provider ref' },
    { key: 'problem', label: 'Problem' },
    { key: 'ours', label: 'Ours' },
    { key: 'theirs', label: 'Provider' },
];
const webhookColumns = [
    { key: 'created_at', label: 'Received' },
    { key: 'event_type', label: 'Event' },
    { key: 'event_ref', label: 'Ref' },
    { key: 'error', label: 'Problem' },
    { key: 'attempts', label: 'Attempts' },
];
const errorLabel = {
    amount_mismatch: (row) => (row.event_type.startsWith('payout.') ? 'amount does not match the payout' : 'amount does not match the cash-in'),
    unexpected_status: () => 'arrived when the record could not take it',
    failed_after_paid: () => 'failed after it was paid',
    unknown_ref: (row) => (row.event_type.startsWith('payout.') ? 'no cash-out with this ref' : 'no cash-in with this ref'),
    paid_after_refund: () => 'paid after we refunded',
    provider_mismatch: () => 'ref belongs to another provider',
    processing_error: () => 'gave up after repeated errors',
};

const clean = computed(() => props.mismatches.length === 0 && props.webhook_problems.length === 0);
const subtitle = computed(() => `${props.day} (Manila)${props.provider ? ` · ${props.provider}` : ''}`);
</script>

<template>
    <AdminLayout title="Settlements" :subtitle="subtitle">
        <div v-if="payments_fake" class="mb-4 rounded-md bg-danger-soft px-3 py-2 text-sm font-semibold text-danger">
            FAKE PROVIDER — test money. The report below is built from the fake provider's own events.
        </div>
        <div v-if="!payments_live" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm text-caution">
            Payments not live — there is nothing to compare.
        </div>

        <form class="mb-4 flex flex-wrap items-end gap-2" @submit.prevent="show">
            <label class="flex flex-col text-sm">
                <span class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">Day (Manila)</span>
                <input v-model="picked" type="date" :max="yesterday" class="rounded-md border border-line bg-white px-2 py-1 text-sm" />
            </label>
            <button type="submit" class="rounded-md border border-line bg-white px-3 py-1 text-sm font-semibold hover:bg-brand-soft">Compare</button>
        </form>

        <section class="mb-6 grid gap-4 sm:grid-cols-2">
            <div v-for="kind in kinds" :key="kind.key" class="rounded-lg border border-line bg-white p-4">
                <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted">{{ kind.label }}</h3>
                <dl class="grid grid-cols-2 gap-2">
                    <div>
                        <dt class="text-xs text-muted">Ours</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ money(totals[kind.key].ours) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted">Provider</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ money(totals[kind.key].theirs) }}</dd>
                    </div>
                </dl>
                <Badge v-if="totals[kind.key].ours !== totals[kind.key].theirs" tone="red" class="mt-2">totals differ</Badge>
            </div>
        </section>

        <p v-if="payments_live && clean" class="mb-6 rounded-md bg-brand-soft px-3 py-2 text-sm text-brand">Every line matches and no provider event needs a person.</p>

        <section v-if="mismatches.length > 0" class="mb-6">
            <h2 class="mb-2 text-sm font-semibold">Differences</h2>
            <DataTable :columns="mismatchColumns" :rows="mismatches" empty="No differences.">
                <template #kind="{ row }">{{ row.kind === 'cash_in' ? 'Cash-in' : 'Payout' }}</template>
                <template #ref="{ row }"><span class="font-mono text-xs break-all">{{ row.ref }}</span></template>
                <template #problem="{ row }"><Badge tone="red">{{ problemLabel[row.problem] ?? row.problem }}</Badge></template>
                <template #ours="{ row }"><span class="tabular-nums">{{ money(row.ours) }}</span></template>
                <template #theirs="{ row }"><span class="tabular-nums">{{ money(row.theirs) }}</span></template>
            </DataTable>
        </section>

        <section v-if="webhook_problems.length > 0">
            <h2 class="mb-2 text-sm font-semibold">Provider events that need a person</h2>
            <DataTable :columns="webhookColumns" :rows="webhook_problems" empty="No problem events.">
                <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
                <template #event_ref="{ row }"><span class="font-mono text-xs break-all">{{ row.event_ref ?? '—' }}</span></template>
                <template #error="{ row }"><Badge tone="amber">{{ errorLabel[row.error]?.(row) ?? row.error }}</Badge></template>
                <template #attempts="{ row }"><span class="tabular-nums">{{ row.attempts }}</span></template>
            </DataTable>
        </section>
    </AdminLayout>
</template>
