<script setup>
import { computed, reactive } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { bandLabel, bandTone, statusTone } from './labels.js';

const props = defineProps({
    users: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const form = reactive({
    q: props.filters.q ?? '',
    status: props.filters.status ?? '',
    tier: props.filters.tier ?? '',
    low_standing: props.filters.low_standing ?? false,
});

function search() {
    const query = Object.fromEntries(
        Object.entries({ ...form, low_standing: form.low_standing ? 1 : '' }).filter(([, value]) => value !== '' && value !== null),
    );

    router.get('/admin/users', query, { preserveState: true, preserveScroll: true });
}

const columns = [
    { key: 'display_name', label: 'Name' },
    { key: 'phone', label: 'Phone' },
    { key: 'tier', label: 'Tier' },
    { key: 'status', label: 'Status' },
    { key: 'standing', label: 'Standing' },
    { key: 'rating_avg', label: 'Rating' },
    { key: 'joined_at', label: 'Joined' },
    { key: 'action', label: '' },
];

const subtitle = computed(() => `Newest first · ${props.users.data.length}${props.users.next ? '+' : ''} shown`);
</script>

<template>
    <AdminLayout title="Users" :subtitle="subtitle">
        <form class="mb-3 flex flex-wrap items-end gap-2 rounded-lg border border-line bg-white p-3" role="search" @submit.prevent="search">
            <label class="block min-w-56 flex-1 text-sm text-muted">
                Name, phone (+639… or 09…) or ulid
                <input
                    v-model="form.q"
                    type="search"
                    class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                />
            </label>
            <label class="block text-sm text-muted">
                Status
                <select v-model="form.status" class="mt-1 block rounded-md border border-line bg-white px-3 py-2 text-ink">
                    <option value="">Any</option>
                    <option value="active">Active</option>
                    <option value="suspended">Suspended</option>
                    <option value="closed">Closed</option>
                </select>
            </label>
            <label class="block text-sm text-muted">
                Tier
                <select v-model="form.tier" class="mt-1 block rounded-md border border-line bg-white px-3 py-2 text-ink">
                    <option value="">Any</option>
                    <option :value="0">0 · phone</option>
                    <option :value="1">1 · profile</option>
                    <option :value="2">2 · ID verified</option>
                </select>
            </label>
            <label class="flex items-center gap-2 py-2 text-sm text-ink">
                <input v-model="form.low_standing" type="checkbox" class="size-4 accent-brand" />
                Standing below 50
            </label>
            <button type="submit" class="rounded-md bg-brand px-3 py-2 text-sm font-semibold text-white">Search</button>
        </form>

        <DataTable
            :columns="columns"
            :rows="users.data"
            empty="No users match."
            :row-class="(row) => (row.own_account ? 'bg-stone-50 text-muted' : '')"
        >
            <template #display_name="{ row }">
                {{ row.display_name ?? 'Unnamed user' }}
                <span v-if="row.own_account" class="text-xs text-muted">(your account)</span>
            </template>
            <template #phone="{ row }"><span class="whitespace-nowrap tabular-nums">{{ row.phone }}</span></template>
            <template #status="{ row }"><Badge :tone="statusTone[row.status]">{{ row.status }}</Badge></template>
            <template #standing="{ row }">
                <span class="tabular-nums">{{ row.standing }}</span>
                <Badge class="ml-1" :tone="bandTone[row.standing_band]">{{ bandLabel(row.standing_band) }}</Badge>
            </template>
            <template #rating_avg="{ row }">
                <span class="tabular-nums">{{ row.rating_count ? `${row.rating_avg} (${row.rating_count})` : '—' }}</span>
            </template>
            <template #joined_at="{ row }"><ManilaTime :value="row.joined_at" /></template>
            <template #action="{ row }">
                <Link :href="`/admin/users/${row.ulid}`" class="rounded-md border border-line px-3 py-1 font-semibold hover:bg-brand-soft">Open</Link>
            </template>
        </DataTable>
        <Pager :prev="users.prev" :next="users.next" />
    </AdminLayout>
</template>
