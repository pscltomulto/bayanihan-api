<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';

const props = defineProps({
    barangays: { type: Array, required: true },
    max_radius_m: { type: Number, required: true },
    lat_range: { type: Array, required: true },
    lng_range: { type: Array, required: true },
});

const FIELDS = ['name', 'lat', 'lng', 'radius_m'];

const editing = ref(null);
const draft = ref({});
const pending = ref(null);
const form = useForm({});

function edit(barangay) {
    editing.value = barangay.key;
    draft.value = Object.fromEntries(FIELDS.map((field) => [field, barangay[field]]));
    form.clearErrors();
}

function changes(barangay) {
    const body = Object.fromEntries(FIELDS.filter((field) => draft.value[field] !== barangay[field]).map((field) => [field, draft.value[field]]));

    if ('lat' in body || 'lng' in body) {
        body.lat = draft.value.lat;
        body.lng = draft.value.lng;
    }

    return body;
}

function askSave(barangay) {
    const body = changes(barangay);

    if (Object.keys(body).length === 0) {
        editing.value = null;

        return;
    }

    pending.value = { barangay, body, title: `Save changes to ${barangay.name}?`, confirm: 'Save', danger: false };
}

function askToggle(barangay) {
    pending.value = barangay.active
        ? { barangay, body: { active: false }, title: `Deactivate ${barangay.name}?`, confirm: 'Deactivate', danger: true }
        : { barangay, body: { active: true }, title: `Activate ${barangay.name}?`, confirm: 'Activate', danger: false };
}

function submit(reason) {
    const { barangay, body } = pending.value;

    form.transform(() => ({ ...body, reason })).put(`/admin/barangays/${barangay.key}`, {
        preserveScroll: true,
        onSuccess: () => {
            pending.value = null;
            editing.value = null;
        },
    });
}

const firstError = computed(() => Object.values(form.errors)[0] ?? null);
const active = computed(() => props.barangays.filter((barangay) => barangay.active).length);

const addForm = useForm({ key: '', name: '', lat: '', lng: '', radius_m: 800, active: true, reason: '' });

function add() {
    addForm.post('/admin/barangays', { preserveScroll: true, onSuccess: () => addForm.reset() });
}

const coordinate = (value) => Number(value).toFixed(6);
const input = 'block w-full rounded-md border border-line px-2 py-1 text-ink focus:border-brand focus:outline-none';
</script>

<template>
    <AdminLayout title="Barangays" :subtitle="`${active} of ${barangays.length} active · Dumaguete`">
        <p class="mb-4 text-sm text-muted">
            A task pin must fall inside an active barangay's circle (centre and radius). Changes apply to the next post;
            tasks already posted keep their barangay. Deactivate instead of delete.
        </p>

        <div class="mb-6 overflow-x-auto rounded-lg border border-line bg-white">
            <table class="w-full text-sm">
                <thead class="bg-stone-50 text-left text-xs uppercase tracking-wide text-muted">
                    <tr>
                        <th class="px-3 py-2">Key</th>
                        <th class="px-3 py-2">Name</th>
                        <th class="px-3 py-2 text-right">Latitude</th>
                        <th class="px-3 py-2 text-right">Longitude</th>
                        <th class="px-3 py-2 text-right">Radius (m)</th>
                        <th class="px-3 py-2 text-right">Tasks</th>
                        <th class="px-3 py-2">Status</th>
                        <th class="px-3 py-2"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="barangay in barangays" :key="barangay.key" class="border-t border-line align-middle" :class="barangay.active ? '' : 'text-muted'">
                        <td class="px-3 py-2 font-mono text-xs">{{ barangay.key }}</td>
                        <template v-if="editing === barangay.key">
                            <td class="px-2 py-1"><input v-model="draft.name" maxlength="60" :class="input" aria-label="Name" /></td>
                            <td class="px-2 py-1"><input v-model.number="draft.lat" type="number" step="0.000001" :min="lat_range[0]" :max="lat_range[1]" :class="[input, 'w-28 text-right tabular-nums']" aria-label="Latitude" /></td>
                            <td class="px-2 py-1"><input v-model.number="draft.lng" type="number" step="0.000001" :min="lng_range[0]" :max="lng_range[1]" :class="[input, 'w-28 text-right tabular-nums']" aria-label="Longitude" /></td>
                            <td class="px-2 py-1"><input v-model.number="draft.radius_m" type="number" min="1" :max="max_radius_m" :class="[input, 'w-24 text-right tabular-nums']" aria-label="Radius in metres" /></td>
                        </template>
                        <template v-else>
                            <td class="px-3 py-2">{{ barangay.name }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ coordinate(barangay.lat) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ coordinate(barangay.lng) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ barangay.radius_m }}</td>
                        </template>
                        <td class="px-3 py-2 text-right tabular-nums">{{ barangay.tasks_count }}</td>
                        <td class="px-3 py-2"><Badge :tone="barangay.active ? 'green' : 'grey'">{{ barangay.active ? 'active' : 'inactive' }}</Badge></td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">
                            <template v-if="editing === barangay.key">
                                <button type="button" class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold" @click="editing = null">Cancel</button>
                                <button type="button" class="ml-2 rounded-md bg-brand px-2 py-0.5 text-xs font-semibold text-white" @click="askSave(barangay)">Save</button>
                            </template>
                            <template v-else>
                                <button type="button" class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft" @click="edit(barangay)">Edit</button>
                                <button
                                    type="button"
                                    class="ml-2 rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft"
                                    :class="barangay.active ? 'text-danger' : ''"
                                    @click="askToggle(barangay)"
                                >{{ barangay.active ? 'Deactivate' : 'Activate' }}</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form class="max-w-3xl rounded-lg border border-line bg-white p-4" @submit.prevent="add">
            <h2 class="mb-3 font-semibold">Add a barangay</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="block text-sm text-muted">
                    Key (lower-case, hyphens, permanent)
                    <input v-model="addForm.key" maxlength="40" required :class="[input, 'mt-1 font-mono']" />
                    <span v-if="addForm.errors.key" class="mt-1 block text-sm text-danger">{{ addForm.errors.key }}</span>
                </label>
                <label class="block text-sm text-muted sm:col-span-2">
                    Name
                    <input v-model="addForm.name" maxlength="60" required :class="[input, 'mt-1']" />
                    <span v-if="addForm.errors.name" class="mt-1 block text-sm text-danger">{{ addForm.errors.name }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Centre latitude
                    <input v-model.number="addForm.lat" type="number" step="0.000001" :min="lat_range[0]" :max="lat_range[1]" required :class="[input, 'mt-1 tabular-nums']" />
                    <span v-if="addForm.errors.lat" class="mt-1 block text-sm text-danger">{{ addForm.errors.lat }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Centre longitude
                    <input v-model.number="addForm.lng" type="number" step="0.000001" :min="lng_range[0]" :max="lng_range[1]" required :class="[input, 'mt-1 tabular-nums']" />
                    <span v-if="addForm.errors.lng" class="mt-1 block text-sm text-danger">{{ addForm.errors.lng }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Radius (m)
                    <input v-model.number="addForm.radius_m" type="number" min="1" :max="max_radius_m" required :class="[input, 'mt-1 tabular-nums']" />
                    <span v-if="addForm.errors.radius_m" class="mt-1 block text-sm text-danger">{{ addForm.errors.radius_m }}</span>
                </label>
                <label class="flex items-center gap-2 text-sm text-muted">
                    <input v-model="addForm.active" type="checkbox" />
                    Active at once
                </label>
            </div>
            <label class="mt-3 block text-sm text-muted">
                Reason (kept in the audit log)
                <input v-model="addForm.reason" maxlength="255" required :class="[input, 'mt-1']" />
                <span v-if="addForm.errors.reason" class="mt-1 block text-sm text-danger">{{ addForm.errors.reason }}</span>
            </label>
            <div class="mt-3 flex justify-end">
                <button type="submit" :disabled="addForm.processing" class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50">Add barangay</button>
            </div>
        </form>

        <ConfirmDialog
            :open="pending !== null"
            :title="pending?.title ?? ''"
            :confirm-label="pending?.confirm ?? ''"
            :danger="pending?.danger ?? false"
            with-reason
            reason-label="Reason (kept in the audit log)"
            reason-required
            :processing="form.processing"
            :error="firstError"
            @confirm="submit"
            @cancel="pending = null"
        >
            <p v-if="pending?.body.active === false" class="text-sm text-muted">Pins in this circle are refused from now on; {{ pending.barangay.tasks_count }} posted tasks keep it.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
