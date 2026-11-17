<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import Badge from '../../Components/Badge.vue';

const props = defineProps({
    stats: { type: Object, required: true },
    queues: { type: Object, required: true },
    paymentsLive: { type: Boolean, default: false },
    paymentsFake: { type: Boolean, default: false },
});

const peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 });
const today = new Intl.DateTimeFormat('en-PH', { timeZone: usePage().props.timezone, dateStyle: 'full' }).format(new Date());

const cards = computed(() => {
    const list = [
        { label: 'Tasks posted today', value: props.stats.tasks_posted_today },
        { label: 'Completed today', value: props.stats.tasks_completed_today },
        { label: 'Disputed today', value: props.stats.tasks_disputed_today, alert: props.stats.tasks_disputed_today > 0 },
    ];

    if ('escrow_points' in props.stats) {
        list.push(
            { label: 'Points in escrow', value: peso.format(props.stats.escrow_points) },
            { label: props.paymentsLive ? 'Cash-ins today' : 'Cash-ins today · payments not live', value: peso.format(props.stats.cash_ins_today), off: !props.paymentsLive },
            { label: props.paymentsLive ? 'Cash-outs today' : 'Cash-outs today · payments not live', value: peso.format(props.stats.cash_outs_today), off: !props.paymentsLive },
        );
    }

    return list;
});

const queueRows = computed(() =>
    [
        { key: 'verifications', label: 'ID verification', target: '24 h' },
        { key: 'disputes', label: 'Disputes', target: 'by decision due' },
        { key: 'reports', label: 'Reports & held tasks', target: '24 h' },
        { key: 'failed_payouts', label: 'Failed payouts', target: 'same day' },
        { key: 'fraud_flags', label: 'Fraud flags', target: '48 h' },
        { key: 'low_standing', label: 'Low standing (below 50)', target: 'review' },
    ]
        .filter((row) => props.queues[row.key])
        .map((row) => ({ ...row, ...props.queues[row.key] })),
);

function span(hours) {
    if (hours < 1) {
        return '< 1 h';
    }

    return hours >= 24 ? `${Math.floor(hours / 24)} d ${hours % 24} h` : `${hours} h`;
}

function age(iso) {
    return iso ? span(Math.floor((Date.now() - new Date(iso).getTime()) / 3_600_000)) : '—';
}

function due(iso) {
    if (!iso) {
        return '—';
    }

    const left = new Date(iso).getTime() - Date.now();
    const hours = Math.trunc(Math.abs(left) / 3_600_000);

    return left >= 0 ? `next due in ${span(hours)}` : `overdue by ${span(hours)}`;
}
</script>

<template>
    <AdminLayout title="Dashboard" :subtitle="`${today} · Manila time · numbers refresh every minute`">
        <div v-if="paymentsFake && 'escrow_points' in stats" class="mb-3 rounded-md bg-danger-soft px-3 py-2 text-sm font-semibold text-danger">
            FAKE PROVIDER — test money. Cash-in and cash-out figures come from the fake provider.
        </div>
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <div
                v-for="card in cards"
                :key="card.label"
                class="rounded-lg border bg-white p-3"
                :class="[card.alert ? 'border-danger' : 'border-line', card.off ? 'opacity-60' : '']"
            >
                <div class="text-2xl font-bold" :class="card.alert ? 'text-danger' : ''">{{ card.value }}</div>
                <div class="text-xs text-muted">{{ card.label }}</div>
            </div>
        </div>

        <section class="mt-5">
            <h2 class="mb-2 font-semibold">Queues</h2>
            <div class="overflow-x-auto rounded-lg border border-line bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="bg-stone-50 text-muted">
                        <tr>
                            <th scope="col" class="border-b border-line px-3 py-2 font-semibold">Queue</th>
                            <th scope="col" class="border-b border-line px-3 py-2 font-semibold">Waiting</th>
                            <th scope="col" class="border-b border-line px-3 py-2 font-semibold">Oldest / next due</th>
                            <th scope="col" class="border-b border-line px-3 py-2 font-semibold">Target</th>
                            <th scope="col" class="border-b border-line px-3 py-2"><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in queueRows" :key="row.key">
                            <td class="border-b border-line px-3 py-2">{{ row.label }}</td>
                            <td class="border-b border-line px-3 py-2">
                                {{ row.count }}
                                <Badge v-if="row.overdue > 0" tone="red" class="ml-1">{{ row.overdue }} overdue</Badge>
                            </td>
                            <td class="border-b border-line px-3 py-2">
                                <span v-if="row.key === 'disputes'" :title="row.due_at ? `${row.due_at} UTC` : undefined">{{ due(row.due_at) }}</span>
                                <span v-else :title="row.oldest_at ? `${row.oldest_at} UTC` : undefined">{{ age(row.oldest_at) }}</span>
                            </td>
                            <td class="border-b border-line px-3 py-2 text-muted">{{ row.target }}</td>
                            <td class="border-b border-line px-3 py-2 text-right">
                                <Link :href="row.url" class="rounded-md border border-line px-3 py-1 font-semibold hover:bg-brand-soft">Open</Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminLayout>
</template>
