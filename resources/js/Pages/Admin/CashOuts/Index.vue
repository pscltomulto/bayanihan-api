<script setup>
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { points } from '../Ledger/labels.js';

const props = defineProps({
    cash_outs: { type: Object, required: true },
    filter: { type: String, default: null },
    payments_live: { type: Boolean, required: true },
    payments_fake: { type: Boolean, required: true },
    can_manage: { type: Boolean, required: true },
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
    failedQueue.value ? { key: 'failure', label: 'Why it needs staff' } : { key: 'paid_at', label: 'Paid' },
    ...(props.can_manage ? [{ key: 'action', label: '' }] : []),
]);

const statusTone = { requested: 'blue', processing: 'amber', held: 'amber', paid: 'green', failed: 'red', reversed: 'grey' };
const heldLabel = {
    frozen: 'cash-out frozen',
    suspended: 'user suspended',
    provider_unavailable: 'provider unavailable',
    dormant_review: 'dormant account review',
    fraud_review: 'fraud review',
};
const manilaDay = new Intl.DateTimeFormat('en-CA', { timeZone: usePage().props.timezone });
const today = manilaDay.format(new Date());
const missedTarget = (row) => ['failed', 'held'].includes(row.status) && manilaDay.format(new Date(row.created_at)) < today;
const unknownOutcome = (row) => row.status === 'processing' && row.outcome_unknown;
const subtitle = computed(() =>
    failedQueue.value
        ? `Failed, held and stuck payouts · oldest first · same-day target · ${props.cash_outs.data.length}${props.cash_outs.next ? '+' : ''} shown`
        : `Newest first · ${props.cash_outs.data.length}${props.cash_outs.next ? '+' : ''} shown`,
);

const actions = {
    retry: {
        button: 'Retry payout',
        title: (row) => (row.status === 'failed' ? 'Retry this payout?' : 'Resend this payout?'),
        confirm: 'Retry payout',
        danger: false,
        label: 'Why it is safe to send again',
        note: (row) =>
            row.status === 'failed'
                ? 'The provider said this payout failed. It is sent again with a new provider key.'
                : 'The provider never answered. It is resent with the same provider key, so it cannot be paid twice.',
    },
    refund: {
        button: 'Refund',
        title: () => 'Refund this cash-out?',
        confirm: 'Refund points',
        danger: true,
        label: 'Why the points go back to the user',
        note: (row) =>
            row.held_reason === 'dormant_review'
                ? 'Every cash-out of this user held for the dormant account review is refunded together, and the review mark is cleared.'
                : `The ${points.format(row.points)} points go back to the user's wallet. This cash-out is closed for good.`,
    },
    release: {
        button: 'Release',
        title: () => 'Release this payout?',
        confirm: 'Release payout',
        danger: false,
        label: 'Why it can be sent now',
        note: (row) =>
            row.held_reason === 'dormant_review'
                ? 'Every cash-out of this user held for the dormant account review is sent together, and the review mark is cleared.'
                : 'The payout goes back in line and is sent to the provider.',
    },
    reprocess: {
        button: 'Reprocess events',
        title: () => "Reprocess the provider's events for this payout?",
        confirm: 'Reprocess events',
        danger: false,
        label: 'Why the events are run again',
        note: () => "The provider accepted this payout but its result was never applied. Its payout events are processed again; nothing is sent to the provider.",
    },
};
const path = { retry: 'retry', refund: 'refund', release: 'release', reprocess: 'reprocess-events' };

const form = useForm({});
const acting = ref(null);
const dialog = computed(() => (acting.value === null ? null : actions[acting.value.kind]));

function submit(reason) {
    const { kind, row } = acting.value;

    form.transform(() => ({ reason })).post(`/admin/cash-outs/${row.ulid}/${path[kind]}`, {
        preserveScroll: true,
        onSuccess: () => (acting.value = null),
    });
}
</script>

<template>
    <AdminLayout title="Cash-outs" :subtitle="subtitle">
        <div v-if="payments_fake" class="mb-4 rounded-md bg-danger-soft px-3 py-2 text-sm font-semibold text-danger">
            FAKE PROVIDER — test money. Payouts go to the fake provider, never to a real GCash or Maya account.
        </div>
        <div v-if="!payments_live" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm text-caution">
            Payments not live — no provider is connected. Rows here come from test data only.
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
        <DataTable :columns="columns" :rows="cash_outs.data" :empty="failedQueue ? 'No payouts need staff.' : 'No cash-outs yet.'">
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
                <div class="flex flex-wrap gap-1">
                    <Badge :tone="statusTone[row.status]">{{ row.status }}</Badge>
                    <Badge v-if="row.status === 'held' && row.held_reason" tone="grey">{{ heldLabel[row.held_reason] ?? row.held_reason }}</Badge>
                    <Badge v-if="unknownOutcome(row)" tone="red">outcome unknown — check with the provider</Badge>
                    <Badge v-if="missedTarget(row)" tone="red">past same-day target</Badge>
                </div>
            </template>
            <template #failure="{ row }">
                <template v-if="row.status === 'failed'">
                    <span class="break-words">{{ row.failure_reason ?? '—' }}</span>
                    <span class="block text-xs text-muted">{{ row.retry_count }} {{ row.retry_count === 1 ? 'retry' : 'retries' }} · failed <ManilaTime :value="row.failed_at" /></span>
                </template>
                <template v-else-if="row.status === 'held'">
                    <span>Held: {{ heldLabel[row.held_reason] ?? row.held_reason }}</span>
                    <span class="block text-xs text-muted">since <ManilaTime :value="row.updated_at" /></span>
                </template>
                <template v-else>
                    <span>{{ row.outcome_unknown ? 'No answer from the provider' : 'Accepted, no result yet' }}</span>
                    <span class="block text-xs text-muted">sent <ManilaTime :value="row.attempted_at" /></span>
                </template>
            </template>
            <template #paid_at="{ row }"><ManilaTime :value="row.paid_at" /></template>
            <template #action="{ row }">
                <div class="flex flex-wrap justify-end gap-1">
                    <button
                        v-if="row.can_retry"
                        type="button"
                        class="rounded-md border border-line px-3 py-1 text-sm font-semibold whitespace-nowrap hover:bg-brand-soft"
                        @click="acting = { kind: 'retry', row }"
                    >{{ actions.retry.button }}</button>
                    <span v-else-if="row.retry_available_at" class="self-center text-xs text-muted whitespace-nowrap">
                        Retry from <ManilaTime :value="row.retry_available_at" />
                    </span>
                    <button
                        v-if="row.can_release"
                        type="button"
                        class="rounded-md border border-line px-3 py-1 text-sm font-semibold whitespace-nowrap hover:bg-brand-soft"
                        @click="acting = { kind: 'release', row }"
                    >{{ actions.release.button }}</button>
                    <button
                        v-if="row.can_reprocess"
                        type="button"
                        class="rounded-md border border-line px-3 py-1 text-sm font-semibold whitespace-nowrap hover:bg-brand-soft"
                        @click="acting = { kind: 'reprocess', row }"
                    >{{ actions.reprocess.button }}</button>
                    <button
                        v-if="row.can_refund"
                        type="button"
                        class="rounded-md border border-line px-3 py-1 text-sm font-semibold whitespace-nowrap text-danger hover:bg-danger-soft"
                        @click="acting = { kind: 'refund', row }"
                    >{{ actions.refund.button }}</button>
                    <span v-else-if="row.refund_available_at" class="self-center text-xs text-muted whitespace-nowrap">
                        Refund from <ManilaTime :value="row.refund_available_at" />
                    </span>
                </div>
            </template>
        </DataTable>
        <Pager :prev="cash_outs.prev" :next="cash_outs.next" />

        <ConfirmDialog
            :open="dialog !== null"
            :title="dialog ? dialog.title(acting.row) : ''"
            :confirm-label="dialog?.confirm ?? ''"
            :danger="dialog?.danger ?? false"
            with-reason
            :reason-label="dialog?.label ?? ''"
            reason-required
            :processing="form.processing"
            :error="form.errors.reason ?? null"
            @confirm="submit"
            @cancel="acting = null"
        >
            <p v-if="dialog" class="text-sm text-muted">{{ dialog.note(acting.row) }}</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
