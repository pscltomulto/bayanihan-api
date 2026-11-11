<script setup>
import { computed, reactive } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { bucketLabel, ledgerTypeLabel, points, signed } from './labels.js';

const props = defineProps({
    groups: { type: Object, required: true },
    daily_totals: { type: Array, default: null },
    filters: { type: Object, required: true },
});

const form = reactive({
    user: props.filters.user?.ulid ?? '',
    task: props.filters.task?.ulid ?? '',
    from: props.filters.from,
    to: props.filters.to,
});

function search() {
    const query = Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '' && value !== null));

    router.get('/admin/ledger', query, { preserveState: true, preserveScroll: true });
}

const scope = computed(() => {
    if (props.filters.user) {
        return `Groups touching ${props.filters.user.display_name ?? 'this user'}`;
    }

    if (props.filters.task) {
        return `Groups of the task “${props.filters.task.title}”`;
    }

    return 'Every group';
});

const totalColumns = [
    { key: 'date', label: 'Manila day' },
    { key: 'type', label: 'Type' },
    { key: 'credit', label: 'Credits' },
    { key: 'debit', label: 'Debits' },
];

const groupTotals = computed(() =>
    (props.daily_totals ?? []).reduce(
        (sum, row) => ({ credit: sum.credit + row.credit, debit: sum.debit + row.debit }),
        { credit: 0, debit: 0 },
    ),
);

function groupTitle(group) {
    return [...new Set(group.legs.map((leg) => ledgerTypeLabel(leg.type)))].join(' · ');
}
</script>

<template>
    <AdminLayout title="Ledger" subtitle="Read-only · every money event as one group of legs · newest first">
        <form class="mb-4 flex flex-wrap items-end gap-2 rounded-lg border border-line bg-white p-3" role="search" @submit.prevent="search">
            <label class="block min-w-56 flex-1 text-sm text-muted">
                User ulid
                <input
                    v-model="form.user"
                    type="search"
                    :disabled="form.task !== ''"
                    class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-ink focus:border-brand focus:outline-none disabled:bg-stone-50"
                />
            </label>
            <label class="block min-w-56 flex-1 text-sm text-muted">
                Task ulid
                <input
                    v-model="form.task"
                    type="search"
                    :disabled="form.user !== ''"
                    class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-ink focus:border-brand focus:outline-none disabled:bg-stone-50"
                />
            </label>
            <label class="block text-sm text-muted">
                Totals from (Manila)
                <input v-model="form.from" type="date" class="mt-1 block rounded-md border border-line px-3 py-2 text-ink" />
            </label>
            <label class="block text-sm text-muted">
                to
                <input v-model="form.to" type="date" class="mt-1 block rounded-md border border-line px-3 py-2 text-ink" />
            </label>
            <button type="submit" class="rounded-md bg-brand px-3 py-2 text-sm font-semibold text-white">Show</button>
            <Link v-if="filters.user || filters.task" href="/admin/ledger" class="rounded-md border border-line bg-white px-3 py-2 text-sm font-semibold">Clear</Link>
        </form>

        <section v-if="daily_totals" class="mb-6">
            <h2 class="mb-2 font-semibold">Daily totals <span class="text-sm font-normal text-muted">· all wallets · {{ filters.from }} to {{ filters.to }}</span></h2>
            <DataTable :columns="totalColumns" :rows="daily_totals.map((row) => ({ ...row, key: `${row.date}-${row.type}` }))" row-key="key" empty="No money moved in these days.">
                <template #date="{ row }"><span class="tabular-nums">{{ row.date }}</span></template>
                <template #type="{ row }">{{ ledgerTypeLabel(row.type) }}</template>
                <template #credit="{ row }"><span class="tabular-nums">{{ points.format(row.credit) }}</span></template>
                <template #debit="{ row }"><span class="tabular-nums">{{ points.format(row.debit) }}</span></template>
            </DataTable>
            <p v-if="daily_totals.length" class="mt-1 text-right text-xs text-muted tabular-nums">
                Range total: {{ points.format(groupTotals.credit) }} credited · {{ points.format(groupTotals.debit) }} debited
            </p>
        </section>

        <section>
            <h2 class="mb-2 font-semibold">{{ scope }}</h2>
            <EmptyState v-if="groups.data.length === 0" message="No ledger groups here." />
            <ul v-else class="space-y-3">
                <li v-for="group in groups.data" :key="group.group_ulid" class="rounded-lg border border-line bg-white">
                    <div class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2 text-sm">
                        <span class="font-semibold">{{ groupTitle(group) }}</span>
                        <Badge :tone="group.sum === 0 ? 'green' : 'blue'">sum {{ signed(group.sum) }}</Badge>
                        <Link v-if="group.task" :href="`/admin/tasks/${group.task.ulid}`" class="min-w-0 truncate text-brand hover:underline">{{ group.task.title }}</Link>
                        <span class="flex-1" />
                        <span class="text-muted"><ManilaTime :value="group.created_at" /></span>
                    </div>
                    <p v-if="group.reason" class="border-b border-line px-3 py-1.5 text-sm">
                        <span class="text-muted">{{ group.staff ?? 'Staff' }}:</span> <span class="whitespace-pre-line break-words">{{ group.reason }}</span>
                    </p>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs text-muted">
                                <tr>
                                    <th scope="col" class="px-3 py-1.5 font-semibold">Wallet</th>
                                    <th scope="col" class="px-3 py-1.5 font-semibold">Leg</th>
                                    <th scope="col" class="px-3 py-1.5 font-semibold">Bucket</th>
                                    <th scope="col" class="px-3 py-1.5 text-right font-semibold">Amount</th>
                                    <th scope="col" class="px-3 py-1.5 text-right font-semibold">Balance after</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(leg, index) in group.legs" :key="index" class="border-t border-line">
                                    <td class="px-3 py-1.5">
                                        <span v-if="leg.user_name === 'Platform'" class="font-semibold">Platform</span>
                                        <Link v-else-if="leg.user_ulid" :href="`/admin/users/${leg.user_ulid}`" class="hover:underline">{{ leg.user_name ?? leg.user_ulid }}</Link>
                                    </td>
                                    <td class="px-3 py-1.5">{{ ledgerTypeLabel(leg.type) }}</td>
                                    <td class="px-3 py-1.5 text-muted">{{ bucketLabel(leg.bucket) }}</td>
                                    <td class="px-3 py-1.5 text-right font-semibold tabular-nums" :class="leg.amount < 0 ? 'text-danger' : 'text-brand'">{{ signed(leg.amount) }}</td>
                                    <td class="px-3 py-1.5 text-right tabular-nums text-muted">{{ points.format(leg.balance_after) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </li>
            </ul>
            <nav v-if="groups.first || groups.next" class="mt-3 flex justify-end gap-2 text-sm" aria-label="Pages">
                <Link v-if="groups.first" :href="groups.first" preserve-scroll class="rounded-md border border-line bg-white px-3 py-1.5 font-semibold">Newest</Link>
                <Link v-if="groups.next" :href="groups.next" preserve-scroll class="rounded-md border border-line bg-white px-3 py-1.5 font-semibold">Older</Link>
            </nav>
        </section>
    </AdminLayout>
</template>
