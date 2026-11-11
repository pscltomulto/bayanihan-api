<script setup>
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import { points, signed } from '../Ledger/labels.js';

const props = defineProps({
    user: { type: Object, default: null },
    q: { type: String, default: '' },
    matches: { type: Array, required: true },
    approval_over: { type: Number, required: true },
    max_amount: { type: Number, required: true },
    idempotency_key: { type: String, required: true },
});

const search = ref(props.q);

function find() {
    router.get('/admin/adjustments/create', search.value.trim() === '' ? {} : { q: search.value.trim() }, { preserveState: true });
}

const direction = ref('debit');
const size = ref('');
const reason = ref('');
const form = useForm({ user: props.user?.ulid ?? '', amount: 0, reason: '', idempotency_key: props.idempotency_key });

const amount = computed(() => {
    const value = Number.parseInt(size.value, 10);

    return Number.isNaN(value) || value <= 0 ? 0 : direction.value === 'debit' ? -value : value;
});
const newBalance = computed(() => (props.user ? props.user.available + amount.value : 0));
const overLimit = computed(() => Math.abs(amount.value) + (props.user?.recent_total ?? 0) > props.approval_over);
const blocked = computed(() => overLimit.value && !props.user?.second_approver && props.user?.staff_linked);

function submit() {
    form.transform(() => ({ user: props.user.ulid, amount: amount.value, reason: reason.value.trim(), idempotency_key: props.idempotency_key })).post('/admin/adjustments', { preserveScroll: true });
}
</script>

<template>
    <AdminLayout title="New adjustment" subtitle="A correction posted as new ledger rows between the user and the platform wallet">
        <div class="max-w-2xl space-y-4">
            <section class="rounded-lg border border-line bg-white p-4">
                <h2 class="font-semibold">User</h2>
                <div v-if="user" class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <Link :href="`/admin/users/${user.ulid}`" class="font-semibold hover:underline">{{ user.display_name ?? 'Unnamed user' }}</Link>
                    <span class="font-mono text-xs text-muted">{{ user.ulid }}</span>
                    <span class="flex-1" />
                    <span class="tabular-nums">Available: <span class="font-semibold">{{ points.format(user.available) }}</span></span>
                    <Link href="/admin/adjustments/create" class="text-brand hover:underline">Change</Link>
                </div>
                <template v-else>
                    <form class="mt-2 flex gap-2" role="search" @submit.prevent="find">
                        <input
                            v-model="search"
                            type="search"
                            placeholder="Display name or user ulid"
                            class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-brand focus:outline-none"
                        />
                        <button type="submit" class="rounded-md bg-brand px-3 py-2 text-sm font-semibold text-white">Find</button>
                    </form>
                    <ul v-if="matches.length" class="mt-2 divide-y divide-line text-sm">
                        <li v-for="match in matches" :key="match.ulid" class="flex items-center gap-2 py-1.5">
                            <span class="flex-1">{{ match.display_name ?? 'Unnamed user' }}</span>
                            <span class="font-mono text-xs text-muted">{{ match.ulid }}</span>
                            <Link :href="`/admin/adjustments/create?user=${match.ulid}`" class="rounded-md border border-line px-2.5 py-1 font-semibold hover:bg-brand-soft">Choose</Link>
                        </li>
                    </ul>
                    <EmptyState v-else-if="q" class="mt-2" message="No user matches." />
                </template>
            </section>

            <div v-if="user && user.own_account" class="rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
                Your own account — another staff member must act.
            </div>

            <form v-else-if="user" class="space-y-3 rounded-lg border border-line bg-white p-4" @submit.prevent="submit">
                <fieldset class="flex gap-4 text-sm">
                    <legend class="mb-1 text-muted">Direction</legend>
                    <label class="flex items-center gap-1.5"><input v-model="direction" type="radio" value="debit" /> Take points from the user</label>
                    <label class="flex items-center gap-1.5"><input v-model="direction" type="radio" value="credit" /> Give points to the user</label>
                </fieldset>
                <label class="block text-sm text-muted">
                    Points
                    <input
                        v-model="size"
                        type="number"
                        min="1"
                        :max="max_amount"
                        step="1"
                        required
                        class="mt-1 block w-40 rounded-md border border-line px-3 py-2 text-ink tabular-nums focus:border-brand focus:outline-none"
                    />
                    <span v-if="form.errors.amount" class="mt-1 block text-sm text-danger">{{ form.errors.amount }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Reason (kept in the ledger and the audit log)
                    <textarea
                        v-model="reason"
                        rows="3"
                        maxlength="255"
                        required
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                    />
                    <span v-if="form.errors.reason" class="mt-1 block text-sm text-danger">{{ form.errors.reason }}</span>
                </label>

                <dl class="grid grid-cols-3 gap-2 text-sm">
                    <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Now</dt><dd class="font-semibold tabular-nums">{{ points.format(user.available) }}</dd></div>
                    <div class="rounded-md bg-canvas px-3 py-2"><dt class="text-xs text-muted">Change</dt><dd class="font-semibold tabular-nums" :class="amount < 0 ? 'text-danger' : 'text-brand'">{{ signed(amount) }}</dd></div>
                    <div class="rounded-md bg-canvas px-3 py-2" :class="newBalance < 0 ? 'bg-danger-soft' : ''"><dt class="text-xs text-muted">After</dt><dd class="font-semibold tabular-nums" :class="newBalance < 0 ? 'text-danger' : ''">{{ points.format(newBalance) }}</dd></div>
                </dl>
                <p v-if="newBalance < 0" class="text-sm text-danger">The user doesn't have that many points available.</p>
                <p v-else-if="overLimit && user.second_approver" class="text-sm text-caution">Over ₱{{ points.format(approval_over) }}<template v-if="user.recent_total > 0"> with your ₱{{ points.format(user.recent_total) }} of adjustments to this user in the last 24 hours</template>: this waits for a second staff member's approval.</p>
                <p v-else-if="blocked" class="text-sm text-danger">Over ₱{{ points.format(approval_over) }}, no other staff member can approve it, and this user is linked to a staff account: it can't be posted.</p>
                <p v-else-if="overLimit" class="text-sm text-caution">Over ₱{{ points.format(approval_over) }}, but no other staff member can approve it: it posts at once and the audit log records that.</p>

                <div class="flex justify-end gap-2">
                    <Link href="/admin/adjustments" class="rounded-md border border-line bg-white px-3 py-1.5 text-sm font-semibold">Cancel</Link>
                    <button
                        type="submit"
                        :disabled="form.processing || amount === 0 || reason.trim() === '' || newBalance < 0 || blocked"
                        class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50"
                    >{{ overLimit && user.second_approver ? 'Ask for approval' : 'Post adjustment' }}</button>
                </div>
            </form>
        </div>
    </AdminLayout>
</template>
