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

const kindLabel = { pair_trading: 'Pair trading', fast_cash_out: 'Fast cash-out' };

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
            Raised daily by the pair-trading rule: the same two users completing several tasks with each other in a short time.
            Clear a flag when the pair checks out; freeze cash-out, or open the user to suspend them, when it does not.
        </p>

        <EmptyState v-if="flags.length === 0" message="No open fraud flags." />

        <ul v-else class="flex flex-col gap-4">
            <li v-for="flag in flags" :key="flag.ulid" class="rounded-lg border border-line bg-white p-4">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <Badge tone="amber">{{ kindLabel[flag.kind] ?? flag.kind }}</Badge>
                    <span class="text-sm tabular-nums">{{ flag.count }} completed tasks together</span>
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

                    <section>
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
