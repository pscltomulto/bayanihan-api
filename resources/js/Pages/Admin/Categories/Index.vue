<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';

defineProps({
    categories: { type: Array, required: true },
});

const FIELDS = ['label_en', 'label_fil', 'icon', 'sort'];

const editing = ref(null);
const draft = ref({});
const pending = ref(null);
const form = useForm({});

function edit(category) {
    editing.value = category.key;
    draft.value = Object.fromEntries(FIELDS.map((field) => [field, category[field]]));
    form.clearErrors();
}

function changes(category) {
    return Object.fromEntries(FIELDS.filter((field) => draft.value[field] !== category[field]).map((field) => [field, draft.value[field]]));
}

function askSave(category) {
    const body = changes(category);

    if (Object.keys(body).length === 0) {
        editing.value = null;

        return;
    }

    pending.value = { category, body, title: `Save changes to ${category.label_en}?`, confirm: 'Save', danger: false };
}

function askToggle(category) {
    pending.value = category.active
        ? { category, body: { active: false }, title: `Deactivate ${category.label_en}?`, confirm: 'Deactivate', danger: true }
        : { category, body: { active: true }, title: `Activate ${category.label_en}?`, confirm: 'Activate', danger: false };
}

function submit(reason) {
    const { category, body } = pending.value;

    form.transform(() => ({ ...body, reason })).put(`/admin/categories/${category.key}`, {
        preserveScroll: true,
        onSuccess: () => {
            pending.value = null;
            editing.value = null;
        },
    });
}

const firstError = computed(() => Object.values(form.errors)[0] ?? null);

const addForm = useForm({ key: '', label_en: '', label_fil: '', icon: '', sort: 0, active: true, reason: '' });

function add() {
    addForm.post('/admin/categories', { preserveScroll: true, onSuccess: () => addForm.reset() });
}

const input = 'block w-full rounded-md border border-line px-2 py-1 text-ink focus:border-brand focus:outline-none';
</script>

<template>
    <AdminLayout title="Categories" :subtitle="`${categories.length} categories · deactivate instead of delete`">
        <p class="mb-4 text-sm text-muted">
            A deactivated category disappears from posting, skills and the feed filter; tasks already posted keep it.
            Icons are Material icon names, as the app shows them.
        </p>

        <div class="mb-6 overflow-x-auto rounded-lg border border-line bg-white">
            <table class="w-full text-sm">
                <thead class="bg-stone-50 text-left text-xs uppercase tracking-wide text-muted">
                    <tr>
                        <th class="px-3 py-2">Key</th>
                        <th class="px-3 py-2">English</th>
                        <th class="px-3 py-2">Filipino</th>
                        <th class="px-3 py-2">Icon</th>
                        <th class="px-3 py-2 text-right">Sort</th>
                        <th class="px-3 py-2 text-right">Tasks</th>
                        <th class="px-3 py-2">Status</th>
                        <th class="px-3 py-2"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="category in categories" :key="category.key" class="border-t border-line align-middle" :class="category.active ? '' : 'text-muted'">
                        <td class="px-3 py-2 font-mono text-xs">{{ category.key }}</td>
                        <template v-if="editing === category.key">
                            <td class="px-2 py-1"><input v-model="draft.label_en" maxlength="40" :class="input" aria-label="English label" /></td>
                            <td class="px-2 py-1"><input v-model="draft.label_fil" maxlength="40" :class="input" aria-label="Filipino label" /></td>
                            <td class="px-2 py-1"><input v-model="draft.icon" maxlength="40" :class="input" aria-label="Icon" /></td>
                            <td class="px-2 py-1"><input v-model.number="draft.sort" type="number" min="0" max="65535" :class="[input, 'w-20 text-right tabular-nums']" aria-label="Sort" /></td>
                        </template>
                        <template v-else>
                            <td class="px-3 py-2">{{ category.label_en }}</td>
                            <td class="px-3 py-2">{{ category.label_fil }}</td>
                            <td class="px-3 py-2 font-mono text-xs">{{ category.icon }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ category.sort }}</td>
                        </template>
                        <td class="px-3 py-2 text-right tabular-nums">{{ category.tasks_count }}</td>
                        <td class="px-3 py-2"><Badge :tone="category.active ? 'green' : 'grey'">{{ category.active ? 'active' : 'inactive' }}</Badge></td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">
                            <template v-if="editing === category.key">
                                <button type="button" class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold" @click="editing = null">Cancel</button>
                                <button type="button" class="ml-2 rounded-md bg-brand px-2 py-0.5 text-xs font-semibold text-white" @click="askSave(category)">Save</button>
                            </template>
                            <template v-else>
                                <button type="button" class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft" @click="edit(category)">Edit</button>
                                <button
                                    type="button"
                                    class="ml-2 rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft"
                                    :class="category.active ? 'text-danger' : ''"
                                    @click="askToggle(category)"
                                >{{ category.active ? 'Deactivate' : 'Activate' }}</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form class="max-w-3xl rounded-lg border border-line bg-white p-4" @submit.prevent="add">
            <h2 class="mb-3 font-semibold">Add a category</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="block text-sm text-muted">
                    Key (lower_snake_case, permanent)
                    <input v-model="addForm.key" maxlength="32" required :class="[input, 'mt-1 font-mono']" />
                    <span v-if="addForm.errors.key" class="mt-1 block text-sm text-danger">{{ addForm.errors.key }}</span>
                </label>
                <label class="block text-sm text-muted">
                    English label
                    <input v-model="addForm.label_en" maxlength="40" required :class="[input, 'mt-1']" />
                    <span v-if="addForm.errors.label_en" class="mt-1 block text-sm text-danger">{{ addForm.errors.label_en }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Filipino label
                    <input v-model="addForm.label_fil" maxlength="40" required :class="[input, 'mt-1']" />
                    <span v-if="addForm.errors.label_fil" class="mt-1 block text-sm text-danger">{{ addForm.errors.label_fil }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Icon
                    <input v-model="addForm.icon" maxlength="40" required :class="[input, 'mt-1 font-mono']" />
                    <span v-if="addForm.errors.icon" class="mt-1 block text-sm text-danger">{{ addForm.errors.icon }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Sort
                    <input v-model.number="addForm.sort" type="number" min="0" max="65535" required :class="[input, 'mt-1 tabular-nums']" />
                    <span v-if="addForm.errors.sort" class="mt-1 block text-sm text-danger">{{ addForm.errors.sort }}</span>
                </label>
                <label class="flex items-center gap-2 self-end pb-1 text-sm text-muted">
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
                <button type="submit" :disabled="addForm.processing" class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50">Add category</button>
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
            <p v-if="pending?.body.active === false" class="text-sm text-muted">New tasks can no longer use it; {{ pending.category.tasks_count }} posted tasks keep it.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
