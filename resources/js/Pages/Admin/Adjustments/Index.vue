<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { points, signed } from '../Ledger/labels.js';

const props = defineProps({
    pending: { type: Array, required: true },
    done: { type: Array, required: true },
    approval_over: { type: Number, required: true },
});

const statusTone = { pending: 'amber', executed: 'green', rejected: 'grey', expired: 'red' };

const pendingColumns = [
    { key: 'created_at', label: 'Asked' },
    { key: 'user', label: 'User' },
    { key: 'amount', label: 'Points' },
    { key: 'reason', label: 'Reason' },
    { key: 'requested_by', label: 'Asked by' },
    { key: 'expires_at', label: 'Expires' },
    { key: 'action', label: '' },
];

const doneColumns = [
    { key: 'created_at', label: 'Asked' },
    { key: 'user', label: 'User' },
    { key: 'amount', label: 'Points' },
    { key: 'reason', label: 'Reason' },
    { key: 'requested_by', label: 'Asked by' },
    { key: 'status', label: 'Outcome' },
];

const form = useForm({});
const deciding = ref(null);
const approving = computed(() => deciding.value?.kind === 'approve');
const newBalance = computed(() => (deciding.value ? deciding.value.row.user.available + deciding.value.row.amount : 0));

function decide(text) {
    const { row, kind } = deciding.value;

    form.transform(() => (kind === 'approve' ? {} : { reason: text })).post(`/admin/adjustments/${row.ulid}/${kind}`, {
        preserveScroll: true,
        onSuccess: () => (deciding.value = null),
    });
}

const subtitle = computed(() => `Over ₱${points.format(props.approval_over)} needs a second staff member when one is eligible · ${props.pending.length} pending`);
</script>

<template>
    <AdminLayout title="Adjustments" :subtitle="subtitle">
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <p class="flex-1 text-sm text-muted">Corrections are new ledger rows. The ledger rows carry who asked; the audit log also names who approved.</p>
            <Link href="/admin/adjustments/create" class="rounded-md bg-brand px-3 py-2 text-sm font-semibold text-white">New adjustment</Link>
        </div>

        <section class="mb-6">
            <h2 class="mb-2 font-semibold">Waiting for a second approval</h2>
            <DataTable :columns="pendingColumns" :rows="pending" empty="Nothing is waiting for approval.">
                <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
                <template #user="{ row }">
                    <Link :href="`/admin/users/${row.user.ulid}`" class="hover:underline">{{ row.user.display_name ?? row.user.ulid }}</Link>
                    <span class="block text-xs text-muted tabular-nums">has {{ points.format(row.user.available) }}</span>
                </template>
                <template #amount="{ row }">
                    <span class="font-semibold tabular-nums" :class="row.amount < 0 ? 'text-danger' : 'text-brand'">{{ signed(row.amount) }}</span>
                </template>
                <template #reason="{ row }"><span class="whitespace-pre-line break-words">{{ row.reason }}</span></template>
                <template #requested_by="{ row }">
                    {{ row.requested_by ?? 'Former staff' }}
                    <span v-if="row.own_request" class="block text-xs text-muted">(you)</span>
                </template>
                <template #expires_at="{ row }"><ManilaTime :value="row.expires_at" /></template>
                <template #action="{ row }">
                    <div class="flex justify-end gap-1.5">
                        <button
                            v-if="row.can_approve"
                            type="button"
                            class="rounded-md bg-brand px-3 py-1 text-sm font-semibold text-white"
                            @click="deciding = { row, kind: 'approve' }"
                        >Approve</button>
                        <button
                            v-if="row.can_reject"
                            type="button"
                            class="rounded-md border border-line px-3 py-1 text-sm font-semibold hover:bg-brand-soft"
                            @click="deciding = { row, kind: 'reject' }"
                        >Reject</button>
                        <span v-if="!row.can_approve && !row.can_reject" class="text-xs text-muted">Another staff member must act</span>
                    </div>
                </template>
            </DataTable>
        </section>

        <section>
            <h2 class="mb-2 font-semibold">Decided and expired</h2>
            <DataTable :columns="doneColumns" :rows="done" empty="No decided requests yet.">
                <template #created_at="{ row }"><ManilaTime :value="row.created_at" /></template>
                <template #user="{ row }">
                    <Link :href="`/admin/users/${row.user.ulid}`" class="hover:underline">{{ row.user.display_name ?? row.user.ulid }}</Link>
                </template>
                <template #amount="{ row }">
                    <span class="tabular-nums" :class="row.amount < 0 ? 'text-danger' : 'text-brand'">{{ signed(row.amount) }}</span>
                </template>
                <template #reason="{ row }"><span class="whitespace-pre-line break-words">{{ row.reason }}</span></template>
                <template #requested_by="{ row }">{{ row.requested_by ?? 'Former staff' }}</template>
                <template #status="{ row }">
                    <Badge :tone="statusTone[row.status]">{{ row.status }}</Badge>
                    <span v-if="row.decided_by" class="block text-xs text-muted">by {{ row.decided_by }} · <ManilaTime :value="row.decided_at" /></span>
                    <span v-else-if="row.status === 'expired'" class="block text-xs text-muted"><ManilaTime :value="row.expires_at" /></span>
                </template>
            </DataTable>
        </section>

        <ConfirmDialog
            :open="deciding !== null"
            :title="approving ? 'Approve this adjustment?' : 'Reject this adjustment?'"
            :confirm-label="approving ? 'Approve and post' : 'Reject'"
            :danger="!approving"
            :with-reason="!approving"
            reason-label="Why it is rejected"
            reason-required
            :processing="form.processing"
            :error="form.errors.reason ?? null"
            @confirm="decide"
            @cancel="deciding = null"
        >
            <dl v-if="deciding" class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                <dt class="text-muted">User</dt>
                <dd>{{ deciding.row.user.display_name ?? deciding.row.user.ulid }}</dd>
                <dt class="text-muted">Asked by</dt>
                <dd>{{ deciding.row.requested_by ?? 'Former staff' }}</dd>
                <dt class="text-muted">Points</dt>
                <dd class="font-semibold tabular-nums" :class="deciding.row.amount < 0 ? 'text-danger' : 'text-brand'">{{ signed(deciding.row.amount) }}</dd>
                <dt class="text-muted">Reason</dt>
                <dd class="whitespace-pre-line break-words">{{ deciding.row.reason }}</dd>
                <dt class="text-muted">Balance now</dt>
                <dd class="tabular-nums">{{ points.format(deciding.row.user.available) }}</dd>
                <template v-if="approving">
                    <dt class="text-muted">Balance after</dt>
                    <dd class="tabular-nums" :class="newBalance < 0 ? 'font-semibold text-danger' : ''">{{ points.format(newBalance) }}</dd>
                </template>
            </dl>
            <p v-if="approving && newBalance < 0" class="text-sm text-danger">The user no longer has enough points; approval will be refused.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
