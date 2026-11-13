<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import DataTable from '../../../Components/DataTable.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import Pager from '../../../Components/Pager.vue';
import { idTypeLabel } from './labels.js';

const props = defineProps({
    verifications: { type: Object, required: true },
});

const columns = [
    { key: 'submitted_at', label: 'Submitted' },
    { key: 'display_name', label: 'Name on profile' },
    { key: 'barangay', label: 'Barangay' },
    { key: 'id_type', label: 'ID type' },
    { key: 'joined_at', label: 'Joined' },
    { key: 'action', label: '' },
];

const subtitle = computed(() => `Oldest first · target 24 hours · ${props.verifications.data.length}${props.verifications.next ? '+' : ''} waiting`);
</script>

<template>
    <AdminLayout title="ID verification" :subtitle="subtitle">
        <DataTable
            :columns="columns"
            :rows="verifications.data"
            empty="No ID checks waiting."
            :row-class="(row) => (row.own_account ? 'bg-stone-50 text-muted' : '')"
        >
            <template #submitted_at="{ row }">
                <Badge v-if="row.overdue" tone="amber"><ManilaTime :value="row.submitted_at" /></Badge>
                <ManilaTime v-else :value="row.submitted_at" />
            </template>
            <template #display_name="{ row }">
                {{ row.display_name ?? '—' }}
                <span v-if="row.own_account" class="text-xs text-muted">(your account)</span>
                <Badge v-if="row.dormant" tone="amber" class="ml-1">Dormant · first ID check</Badge>
                <Badge v-else-if="row.reverification" tone="blue" class="ml-1">Re-verification</Badge>
            </template>
            <template #barangay="{ row }">{{ row.barangay ?? '—' }}</template>
            <template #id_type="{ row }">{{ idTypeLabel(row.id_type) }}</template>
            <template #joined_at="{ row }"><ManilaTime :value="row.joined_at" date-only /></template>
            <template #action="{ row }">
                <span v-if="row.own_account" class="text-xs">Another staff member must review</span>
                <Link
                    v-else
                    :href="`/admin/verifications/${row.ulid}`"
                    class="rounded-md px-3 py-1 font-semibold"
                    :class="row.overdue ? 'bg-brand text-white' : 'border border-line hover:bg-brand-soft'"
                >Review</Link>
            </template>
        </DataTable>
        <Pager :prev="verifications.prev" :next="verifications.next" />
    </AdminLayout>
</template>
