<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { actionLabel, reasonLabel } from '../Reports/labels.js';
import { bandLabel, bandTone, logActionLabel, statusTone } from './labels.js';

const props = defineProps({
    user: { type: Object, required: true },
    wallet: { type: Object, default: null },
    posted_tasks: { type: Array, required: true },
    worked_tasks: { type: Array, required: true },
    in_flight_tasks: { type: Array, required: true },
    reports_received: { type: Array, required: true },
    reports_made: { type: Array, required: true },
    disputes: { type: Array, required: true },
    notes: { type: Array, required: true },
    history: { type: Array, required: true },
    own_account: { type: Boolean, required: true },
    consent: { type: Object, default: null },
    fraud_flag: { type: String, default: null },
    can: { type: Object, required: true },
});

const base = computed(() => `/admin/users/${props.user.ulid}`);
const hasWallet = computed(() => props.wallet !== null && props.wallet !== undefined);

const actions = computed(() => [
    props.can.warn && { key: 'warn', label: 'Warn', field: 'message', fieldLabel: 'Message to the user (up to 300 characters, plain text)', hint: 'The user gets an in-app notice and a push with exactly this message. Their standing does not change.' },
    props.can.suspend && { key: 'suspend', label: 'Suspend', danger: true, fieldLabel: 'Reason (shown to the user)', hint: 'Their open tasks are removed with a full refund and their pending applications withdrawn.' },
    props.can.reinstate && { key: 'reinstate', label: 'Reinstate', hint: 'The account becomes active again.' },
    props.can.reset_tier && { key: 'reset-tier', label: 'Reset tier to 1', danger: true, hint: 'ID verification is revoked. The user must submit a new ID; the old approved check stays in the history.' },
].filter(Boolean));

const form = useForm({});
const pending = ref(null);
const pendingField = computed(() => pending.value?.field ?? 'reason');

function run(text) {
    const fromFlag = pending.value.key === 'suspend' && props.fraud_flag ? { fraud_flag: props.fraud_flag } : {};

    form.transform(() => ({ [pendingField.value]: text, ...fromFlag })).post(`${base.value}/${pending.value.key}`, {
        preserveScroll: true,
        onSuccess: () => (pending.value = null),
    });
}

const noteForm = useForm({ note: '' });

function addNote() {
    noteForm.post(`${base.value}/notes`, { preserveScroll: true, onSuccess: () => noteForm.reset() });
}

const taskTone = { open: 'blue', assigned: 'amber', in_progress: 'amber', proof_submitted: 'amber', disputed: 'red', completed: 'green', cancelled: 'grey' };
const reportTone = { open: 'amber', dismissed: 'grey', actioned: 'green' };
const counterLabels = {
    tasks_done: 'Tasks done',
    tasks_posted: 'Tasks posted',
    tasks_cancelled: 'Tasks cancelled',
    dropouts: 'Dropouts',
    disputes_opened: 'Disputes opened',
    disputes_lost: 'Disputes lost',
    reports_received: 'Reports received',
};

function changes(entry) {
    const keys = [...new Set([...Object.keys(entry.before ?? {}), ...Object.keys(entry.after ?? {})])];

    return keys.map((key) => `${key}: ${entry.before?.[key] ?? '—'} → ${entry.after?.[key] ?? '—'}`).join(', ');
}
</script>

<template>
    <AdminLayout :title="user.display_name ?? 'Unnamed user'" :subtitle="user.ulid">
        <div v-if="own_account" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            Your own account — another staff member must act.
        </div>
        <div v-else-if="user.status === 'closed' || user.deleted" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            This account is closed. It can be viewed but not changed.
        </div>

        <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
            <div class="min-w-0 space-y-4">
                <section class="rounded-lg border border-line bg-white p-4">
                    <div class="flex items-center gap-3">
                        <img v-if="user.photo_url" :src="user.photo_url" alt="" class="size-14 rounded-full border border-line object-cover" />
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <Badge :tone="statusTone[user.status]">{{ user.status }}</Badge>
                                <Badge tone="blue">Tier {{ user.tier }}</Badge>
                                <Badge :tone="bandTone[user.standing_band]">Standing {{ user.standing }} · {{ bandLabel(user.standing_band) }}</Badge>
                            </div>
                            <p v-if="user.suspended_reason" class="mt-1 text-sm text-danger">Suspended: {{ user.suspended_reason }}</p>
                        </div>
                    </div>
                    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-muted">Phone</dt>
                        <dd class="tabular-nums">{{ user.phone }}</dd>
                        <dt class="text-muted">Legal name</dt>
                        <dd>{{ user.legal_name ?? '—' }}</dd>
                        <dt class="text-muted">Birth date</dt>
                        <dd class="tabular-nums">{{ user.birth_date ?? '—' }}</dd>
                        <dt class="text-muted">Barangay</dt>
                        <dd>{{ user.barangay ?? '—' }}</dd>
                        <dt class="text-muted">Rating</dt>
                        <dd class="tabular-nums">{{ user.rating_count ? `${user.rating_avg} from ${user.rating_count}` : 'No ratings yet' }}</dd>
                        <dt class="text-muted">Flagged chat messages</dt>
                        <dd class="tabular-nums">{{ user.flagged_messages }}</dd>
                        <dt class="text-muted">Last active</dt>
                        <dd><ManilaTime :value="user.last_active_at" /></dd>
                        <dt class="text-muted">Terms and privacy</dt>
                        <dd v-if="consent">
                            Terms v{{ consent.terms_version }} and Privacy v{{ consent.privacy_version }} accepted <ManilaTime :value="consent.accepted_at" />
                            <span v-if="!consent.current" class="block text-xs text-muted">Older versions; asked again at the next sign-in.</span>
                        </dd>
                        <dd v-else>Not accepted</dd>
                    </dl>
                    <dl class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div v-for="(label, key) in counterLabels" :key="key" class="rounded-md bg-canvas px-3 py-2">
                            <dt class="text-xs text-muted">{{ label }}</dt>
                            <dd class="font-semibold tabular-nums">{{ user.counters[key] }}</dd>
                        </div>
                    </dl>
                </section>

                <section v-if="hasWallet" class="rounded-lg border border-line bg-white p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="font-semibold">Wallet <Badge v-if="wallet.cash_out_frozen" tone="red">cash-out frozen</Badge></h3>
                        <span class="flex-1" />
                        <Link :href="`/admin/ledger?user=${user.ulid}`" class="text-sm text-brand hover:underline">Ledger</Link>
                        <Link v-if="can.adjust" :href="`/admin/adjustments/create?user=${user.ulid}`" class="text-sm text-brand hover:underline">Adjust points</Link>
                    </div>
                    <dl class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-5">
                        <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Available</dt><dd class="font-semibold tabular-nums">{{ wallet.available }}</dd></div>
                        <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">In escrow</dt><dd class="font-semibold tabular-nums">{{ wallet.locked }}</dd></div>
                        <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Cash-out pending</dt><dd class="font-semibold tabular-nums">{{ wallet.pending_cash_out }}</dd></div>
                        <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Earned</dt><dd class="font-semibold tabular-nums">{{ wallet.lifetime_earned }}</dd></div>
                        <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Cashed in</dt><dd class="font-semibold tabular-nums">{{ wallet.lifetime_cash_in }}</dd></div>
                    </dl>
                </section>

                <section v-for="list in [{ title: 'Tasks posted', rows: posted_tasks }, { title: 'Tasks worked', rows: worked_tasks }]" :key="list.title" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">{{ list.title }}</h3>
                    <p v-if="list.rows.length === 0" class="mt-1 text-sm text-muted">None.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="task in list.rows" :key="task.ulid" class="flex flex-wrap items-center gap-2 py-2 text-sm">
                            <Badge :tone="taskTone[task.status]">{{ task.status.replaceAll('_', ' ') }}</Badge>
                            <Badge v-if="task.moderation !== 'clean'" tone="amber">{{ task.moderation }}</Badge>
                            <Badge v-if="task.removed" tone="red">removed</Badge>
                            <Link :href="`/admin/tasks/${task.ulid}`" class="min-w-0 flex-1 truncate hover:underline">{{ task.title }}</Link>
                            <span class="text-muted tabular-nums">{{ task.points }} pts · <ManilaTime :value="task.created_at" date-only /></span>
                        </li>
                    </ul>
                </section>

                <section v-for="list in [{ title: 'Reports received', rows: reports_received }, { title: 'Reports made', rows: reports_made }]" :key="list.title" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">{{ list.title }}</h3>
                    <p v-if="list.rows.length === 0" class="mt-1 text-sm text-muted">None.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="(report, index) in list.rows" :key="index" class="flex flex-wrap items-center gap-2 py-2 text-sm">
                            <Badge :tone="reportTone[report.status]">{{ report.status === 'actioned' ? actionLabel(report.action_taken) : report.status }}</Badge>
                            <span class="font-semibold">{{ reasonLabel(report.reason) }}</span>
                            <Link v-if="report.target_ulid" :href="`/admin/reports/${report.type}/${report.target_ulid}`" class="text-muted hover:underline">on a {{ report.type.replace('_', ' ') }}</Link>
                            <span class="ml-auto text-muted"><ManilaTime :value="report.created_at" /></span>
                        </li>
                    </ul>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Disputes</h3>
                    <p v-if="disputes.length === 0" class="mt-1 text-sm text-muted">None.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="dispute in disputes" :key="dispute.ulid" class="flex flex-wrap items-center gap-2 py-2 text-sm">
                            <Badge :tone="dispute.status === 'resolved' ? 'green' : 'amber'">{{ dispute.outcome ?? dispute.status.replaceAll('_', ' ') }}</Badge>
                            <Link :href="`/admin/disputes/${dispute.ulid}`" class="min-w-0 flex-1 truncate hover:underline">{{ dispute.task_title }}</Link>
                            <span class="text-muted">as {{ dispute.role }} · <ManilaTime :value="dispute.opened_at" date-only /></span>
                        </li>
                    </ul>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Staff history</h3>
                    <p v-if="history.length === 0" class="mt-1 text-sm text-muted">No staff actions yet.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="(entry, index) in history" :key="index" class="py-2 text-sm">
                            <p>
                                <span class="font-semibold">{{ logActionLabel(entry.action) }}</span>
                                <span class="text-muted"> by {{ entry.staff ?? 'staff' }} ({{ entry.role }}) · <ManilaTime :value="entry.created_at" /></span>
                            </p>
                            <p class="whitespace-pre-line">{{ entry.reason }}</p>
                            <p v-if="entry.before || entry.after" class="text-xs text-muted">{{ changes(entry) }}</p>
                        </li>
                    </ul>
                </section>
            </div>

            <aside class="space-y-4">
                <div v-if="actions.length" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Actions</h3>
                    <div class="mt-2 flex flex-col gap-2">
                        <button
                            v-for="action in actions"
                            :key="action.key"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm font-semibold"
                            :class="action.danger ? 'bg-danger text-white' : 'border border-line hover:bg-brand-soft'"
                            @click="pending = action"
                        >{{ action.label }}</button>
                    </div>
                </div>

                <div class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Internal notes</h3>
                    <p class="text-xs text-muted">Staff only. The user never sees these.</p>
                    <form v-if="can.note" class="mt-2 space-y-2" @submit.prevent="addNote">
                        <textarea
                            v-model="noteForm.note"
                            rows="3"
                            required
                            maxlength="500"
                            aria-label="New note"
                            class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-brand focus:outline-none"
                        />
                        <p v-if="noteForm.errors.note" class="text-sm text-danger">{{ noteForm.errors.note }}</p>
                        <button type="submit" :disabled="noteForm.processing" class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50">Add note</button>
                    </form>
                    <p v-if="notes.length === 0" class="mt-2 text-sm text-muted">No notes.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="(note, index) in notes" :key="index" class="py-2 text-sm">
                            <p class="whitespace-pre-line">{{ note.reason }}</p>
                            <p class="text-xs text-muted">{{ note.staff ?? 'staff' }} · <ManilaTime :value="note.created_at" /></p>
                        </li>
                    </ul>
                </div>

                <Link href="/admin/users" class="block text-sm text-muted hover:underline">Back to users</Link>
            </aside>
        </div>

        <ConfirmDialog
            :open="pending !== null"
            :title="pending ? `${pending.label}?` : ''"
            :confirm-label="pending?.label ?? 'Confirm'"
            :danger="pending?.danger ?? false"
            :reason-label="pending?.fieldLabel ?? 'Reason (kept in the audit log)'"
            reason-required
            :processing="form.processing"
            :error="form.errors[pendingField]"
            @confirm="run"
            @cancel="pending = null"
        >
            <p class="text-sm text-muted">{{ pending?.hint }}</p>
            <p v-if="pending?.key === 'suspend' && fraud_flag" class="text-sm text-muted">Opened from a fraud flag: suspending marks the flag actioned.</p>
            <div v-if="pending?.key === 'suspend' && in_flight_tasks.length" class="rounded-md bg-caution-soft px-3 py-2 text-sm">
                <p class="font-semibold text-caution">These tasks stay as they are — handle each one:</p>
                <ul class="mt-1 list-disc pl-5">
                    <li v-for="task in in_flight_tasks" :key="task.ulid">
                        <Link :href="`/admin/tasks/${task.ulid}`" class="hover:underline">{{ task.title }}</Link>
                        <span class="text-muted"> ({{ task.status.replaceAll('_', ' ') }}, as {{ task.role }})</span>
                    </li>
                </ul>
            </div>
        </ConfirmDialog>
    </AdminLayout>
</template>
