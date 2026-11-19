<script setup>
import { reactive } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';

const props = defineProps({
    settings: { type: Object, required: true },
    groups: { type: Array, required: true },
    can_edit: { type: Boolean, required: true },
});

const titles = { fees: 'Fees', limits: 'Limits', timers: 'Timers', fraud: 'Fraud rules', retention: 'Retention', app: 'App', location: 'Location' };
const notes = {
    fees: 'Points (1 point = ₱1) and percent. A new fee applies to tasks posted from now on; posted tasks keep the fee stored with them.',
    timers: 'Hours, days or minutes as the name says; at least 1.',
    fraud: 'The daily pair-trading rule: this many completed tasks between the same two users within this many days.',
    retention: 'Days before closed invalid-signature webhooks are deleted and applied webhook payloads are cleared.',
    app: 'The minimum app version is MAJOR.MINOR.PATCH, e.g. 1.4.0.',
    location: 'Read-only: the approximate circles already shown on tasks were drawn with these offsets.',
};

const label = (name) => name.replaceAll('_', ' ');

const drafts = reactive(Object.fromEntries(props.groups.map((group) => [group.key, { ...props.settings[group.key] }])));
const forms = Object.fromEntries(props.groups.map((group) => [group.key, useForm({ reason: '' })]));

function changed(key) {
    const stored = props.settings[key];

    return Object.fromEntries(Object.entries(drafts[key]).filter(([name, value]) => value !== stored[name]));
}

function reset(key) {
    drafts[key] = { ...props.settings[key] };
    forms[key].reset();
    forms[key].clearErrors();
}

function save(key) {
    const form = forms[key];

    form.transform((data) => ({ value: changed(key), reason: data.reason.trim() })).put(`/admin/settings/${key}`, {
        preserveScroll: true,
        onSuccess: () => {
            drafts[key] = { ...props.settings[key] };
            form.reset();
        },
    });
}

const editable = (group) => props.can_edit && group.editable;
</script>

<template>
    <AdminLayout title="Settings" :subtitle="can_edit ? 'Each save needs a reason and is kept in the audit log' : 'Read-only: only the owner changes settings'">
        <div class="max-w-3xl space-y-4">
            <section v-for="group in groups" :key="group.key" class="rounded-lg border border-line bg-white p-4">
                <div class="mb-1 flex flex-wrap items-baseline gap-2">
                    <h2 class="font-semibold">{{ titles[group.key] ?? group.key }}</h2>
                    <span v-if="!group.editable" class="text-xs text-muted">read-only</span>
                    <span class="flex-1" />
                    <span v-if="group.updated_by" class="text-xs text-muted">
                        Last changed <ManilaTime :value="group.updated_at" /> by {{ group.updated_by }}
                    </span>
                </div>
                <p v-if="notes[group.key]" class="mb-3 text-sm text-muted">{{ notes[group.key] }}</p>

                <form v-if="editable(group)" class="space-y-3" @submit.prevent="save(group.key)">
                    <p v-if="forms[group.key].errors.value" class="text-sm text-danger">{{ forms[group.key].errors.value }}</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label v-for="(stored, name) in settings[group.key]" :key="name" class="block text-sm text-muted">
                            <span class="capitalize">{{ label(name) }}</span>
                            <input
                                v-if="typeof stored === 'boolean'"
                                v-model="drafts[group.key][name]"
                                type="checkbox"
                                class="ml-2 align-middle"
                            />
                            <input
                                v-else-if="typeof stored === 'number'"
                                v-model.number="drafts[group.key][name]"
                                type="number"
                                min="0"
                                step="1"
                                class="mt-1 block w-full rounded-md border border-line px-3 py-1.5 text-ink tabular-nums focus:border-brand focus:outline-none"
                                :class="drafts[group.key][name] !== stored ? 'border-brand bg-brand-soft' : ''"
                            />
                            <input
                                v-else
                                v-model="drafts[group.key][name]"
                                type="text"
                                class="mt-1 block w-full rounded-md border border-line px-3 py-1.5 text-ink focus:border-brand focus:outline-none"
                                :class="drafts[group.key][name] !== stored ? 'border-brand bg-brand-soft' : ''"
                            />
                            <span v-if="forms[group.key].errors[`value.${name}`]" class="mt-1 block text-sm text-danger">{{ forms[group.key].errors[`value.${name}`] }}</span>
                        </label>
                    </div>

                    <template v-if="Object.keys(changed(group.key)).length > 0">
                        <label class="block text-sm text-muted">
                            Reason (kept in the audit log)
                            <textarea
                                v-model="forms[group.key].reason"
                                rows="2"
                                maxlength="255"
                                required
                                class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                            />
                            <span v-if="forms[group.key].errors.reason" class="mt-1 block text-sm text-danger">{{ forms[group.key].errors.reason }}</span>
                        </label>
                        <div class="flex justify-end gap-2">
                            <button type="button" class="rounded-md border border-line bg-white px-3 py-1.5 text-sm font-semibold" @click="reset(group.key)">Undo changes</button>
                            <button
                                type="submit"
                                :disabled="forms[group.key].processing || forms[group.key].reason.trim() === ''"
                                class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50"
                            >Save {{ (titles[group.key] ?? group.key).toLowerCase() }}</button>
                        </div>
                    </template>
                </form>

                <dl v-else class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                    <div v-for="(value, name) in settings[group.key]" :key="name" class="flex justify-between gap-2 border-b border-line py-1">
                        <dt class="capitalize text-muted">{{ label(name) }}</dt>
                        <dd class="tabular-nums">{{ typeof value === 'boolean' ? (value ? 'on' : 'off') : value }}</dd>
                    </div>
                </dl>
            </section>
        </div>
    </AdminLayout>
</template>
