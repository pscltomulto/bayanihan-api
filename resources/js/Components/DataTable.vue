<script setup>
import EmptyState from './EmptyState.vue';

defineProps({
    columns: { type: Array, required: true },
    rows: { type: Array, required: true },
    rowKey: { type: String, default: 'ulid' },
    empty: { type: String, default: 'Nothing here.' },
    rowClass: { type: Function, default: () => '' },
});
</script>

<template>
    <EmptyState v-if="rows.length === 0" :message="empty" />
    <div v-else class="overflow-x-auto rounded-lg border border-line bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-stone-50 text-muted">
                <tr>
                    <th v-for="column in columns" :key="column.key" scope="col" class="border-b border-line px-3 py-2 font-semibold">{{ column.label }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row[rowKey]" :class="rowClass(row)">
                    <td v-for="column in columns" :key="column.key" class="border-b border-line px-3 py-2 align-top last:text-right">
                        <slot :name="column.key" :row="row">{{ row[column.key] }}</slot>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
