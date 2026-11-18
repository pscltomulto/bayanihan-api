<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';

const props = defineProps({
    flags: { type: Array, required: true },
    target_hours: { type: Number, required: true },
});

const kindLabel = { pair_trading: 'Pair trading', fast_cash_out: 'Fast cash-out', adjustment_split: 'Adjustment split' };
const pesos = new Intl.NumberFormat('en-PH');
const heldLabel = { frozen: 'a cash-out freeze', suspended: 'a suspension', provider_unavailable: 'an unavailable provider', dormant_review: 'a dormant account review' };

const form = useForm({});
const acting = ref(null);

const dialog = computed(() => {
    if (acting.value === null) {
        return null;
    }

    const { kind, user } = acting.value;
    const name = user ? user.display_name ?? user.ulid : '';

    return {
        clear: { title: 'Clear this flag?', confirm: 'Clear flag', danger: false, label: 'Why these users are not a concern' },
        freeze: { title: `Freeze cash-out for ${name}?`, confirm: 'Freeze cash-out', danger: true, label: 'Why cash-out is frozen' },
        unfreeze: { title: `Unfreeze cash-out for ${name}?`, confirm: 'Unfreeze cash-out', danger: false, label: 'Why cash-out is allowed again' },
        action: { title: 'Mark this flag actioned?', confirm: 'Mark actioned', danger: false, label: `What was done about ${name}` },
    }[kind];
});

function submit(reason) {
    const { kind, flag, user } = acting.value;
    const url = {
        clear: `/admin/fraud-flags/${flag.ulid}/clear`,
        action: `/admin/fraud-flags/${flag.ulid}/action`,
    }[kind] ?? `/admin/users/${user.ulid}/cash-out-${kind}`;
    const body = {
        freeze: { reason, fraud_flag: flag.ulid },
        action: { reason, user: user?.ulid },
    }[kind] ?? { reason };

    form.transform(() => body).post(url, {
        preserveScroll: true,
        onSuccess: () => (acting.value = null),
    });
}

const subtitle = computed(() => `${props.flags.length} open · target ${props.target_hours} h`);
</script>

<template>
    <AdminLayout title="Fraud flags" :subtitle="subtitle">
        <p class="mb-4 text-sm text-muted">
            Pair trading: the same two users completing several tasks with each other in a short time. Fast cash-out: a cash-out soon after a cash-in with no work done in between — a payout held at the request waits for this review.
            Adjustment split: several staff adjusting one user's points under the approval limit. Clear a flag when it checks out; freeze cash-out, or open the user to suspend them, when it does not.
        </p>

        <EmptyState v-if="flags.length === 0" message="No open fraud flags." />

        <ul v-else class="flex flex-col gap-4">
            <li v-for="flag in flags" :key="flag.ulid" class="rounded-lg border border-line bg-white p-4">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <Badge tone="amber">{{ kindLabel[flag.kind] ?? flag.kind }}</Badge>
                    <span v-if="flag.kind === 'pair_trading'" class="text-sm tabular-nums">{{ flag.count }} completed tasks together</span>
                    <span v-else-if="flag.kind === 'fast_cash_out' && flag.cash_out" class="text-sm tabular-nums">₱{{ pesos.format(flag.cash_out.points) }} cash-out within {{ flag.hours }} h of a cash-in</span>
                    <span v-else-if="flag.kind === 'adjustment_split'" class="text-sm tabular-nums">{{ pesos.format(flag.total ?? 0) }} points adjusted by {{ flag.staff_count }} staff within 24 h, no second approval</span>
                    <span class="text-sm text-muted">· raised <ManilaTime :value="flag.created_at" /></span>
                    <Badge v-if="flag.overdue" tone="red">Over {{ target_hours }} h</Badge>
                    <span class="flex-1" />
                    <button
                        v-if="!flag.own_account"
                        type="button"
                        class="rounded-md border border-line px-3 py-1 text-sm font-semibold hover:bg-brand-soft"
                        @click="acting = { kind: 'clear', flag }"
                    >Clear</button>
                    <span v-else class="text-xs text-muted">Your own account — another staff member must act</span>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <section>
                        <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">Users</h3>
                        <ul class="flex flex-col gap-2">
                            <li v-for="user in flag.users" :key="user.ulid" class="flex flex-wrap items-center gap-2 text-sm">
                                <Link :href="`/admin/users/${user.ulid}?fraud_flag=${flag.ulid}`" class="font-medium hover:underline">{{ user.display_name ?? user.ulid }}</Link>
                                <Badge v-if="user.status !== 'active'" tone="grey">{{ user.status }}</Badge>
                                <Badge v-if="user.cash_out_frozen" tone="red">cash-out frozen</Badge>
                                <span class="flex-1" />
                                <template v-if="!flag.own_account">
                                    <button
                                        v-if="user.cash_out_frozen || user.status === 'suspended'"
                                        type="button"
                                        class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft"
                                        @click="acting = { kind: 'action', flag, user }"
                                    >Mark actioned</button>
                                    <button
                                        v-if="!user.cash_out_frozen"
                                        type="button"
                                        class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold text-danger hover:bg-brand-soft"
                                        @click="acting = { kind: 'freeze', flag, user }"
                                    >Freeze cash-out</button>
                                    <button
                                        v-else
                                        type="button"
                                        class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft"
                                        @click="acting = { kind: 'unfreeze', flag, user }"
                                    >Unfreeze</button>
                                </template>
                            </li>
                        </ul>
                    </section>

                    <section v-if="flag.kind === 'fast_cash_out'">
                        <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">Money</h3>
                        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                            <template v-for="cashIn in flag.cash_ins" :key="cashIn.ulid">
                                <dt class="text-muted">Cash-in</dt>
                                <dd class="tabular-nums">₱{{ pesos.format(cashIn.points) }} · paid <ManilaTime :value="cashIn.paid_at" /></dd>
                            </template>
                            <template v-if="flag.cash_out">
                                <dt class="text-muted">Cash-out</dt>
                                <dd class="tabular-nums">
                                    ₱{{ pesos.format(flag.cash_out.points) }} to {{ flag.cash_out.account_number_masked }}
                                    <Badge :tone="flag.cash_out.status === 'held' ? 'amber' : 'grey'" class="ml-1">{{ flag.cash_out.status }}</Badge>
                                </dd>
                            </template>
                        </dl>
                        <p v-if="flag.cash_out?.held_reason === 'fraud_review'" class="mt-2 text-xs text-muted">Clearing the flag sends this held cash-out. Freezing keeps it held; refund it from the cash-outs page.</p>
                        <p v-else-if="flag.cash_out?.status === 'held'" class="mt-2 text-xs text-muted">This payout is held for {{ heldLabel[flag.cash_out.held_reason] ?? flag.cash_out.held_reason }}, not for this review — clearing the flag does not send it.</p>
                        <p v-else-if="flag.source === 'sweep'" class="mt-2 text-xs text-muted">Detected after the request — payout not held.</p>
                        <p v-else-if="flag.cash_out" class="mt-2 text-xs text-muted">This payout is no longer held for this review.</p>
                    </section>

                    <section v-else-if="flag.kind === 'pair_trading'">
                        <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">Tasks</h3>
                        <ul class="flex flex-col gap-1 text-sm">
                            <li v-for="task in flag.tasks" :key="task.ulid" class="flex flex-wrap items-baseline gap-2">
                                <Link :href="`/admin/tasks/${task.ulid}`" class="break-words hover:underline">{{ task.title }}</Link>
                                <span class="text-xs text-muted"><ManilaTime :value="task.completed_at" /></span>
                            </li>
                            <li v-if="flag.tasks.length === 0" class="text-muted">No task details stored.</li>
                        </ul>
                    </section>
                </div>
            </li>
        </ul>

        <ConfirmDialog
            :open="dialog !== null"
            :title="dialog?.title ?? ''"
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
            <p v-if="acting?.kind === 'freeze'" class="text-sm text-muted">The flag is marked actioned. The user keeps their points and can still post and work; only cash-out is refused until unfrozen.</p>
            <p v-if="acting?.kind === 'action'" class="text-sm text-muted">This user is already frozen or suspended. The flag closes; nothing else changes.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
