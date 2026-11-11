<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import EmptyState from '../../../Components/EmptyState.vue';

const props = defineProps({
    words: { type: Array, required: true },
    languages: { type: Array, required: true },
    actions: { type: Array, required: true },
});

const languageLabel = { en: 'English', fil: 'Filipino', ceb: 'Cebuano' };
const actionHelp = { block: 'refuses the post or message', review: 'holds a task for staff review and flags chat' };

const filter = ref('');
const language = ref('all');

const shown = computed(() => {
    const needle = filter.value.trim().toLowerCase();

    return props.words.filter((word) => (language.value === 'all' || word.language === language.value) && (needle === '' || word.word.toLowerCase().includes(needle)));
});

const addForm = useForm({ word: '', language: 'fil', action: 'block', reason: '' });

function add() {
    addForm.transform((data) => ({ ...data, word: data.word.trim(), reason: data.reason.trim() })).post('/admin/moderation-words', {
        preserveScroll: true,
        onSuccess: () => addForm.reset('word', 'reason'),
    });
}

const form = useForm({});
const acting = ref(null);

const other = (action) => (action === 'block' ? 'review' : 'block');

const dialog = computed(() => {
    if (acting.value === null) {
        return null;
    }

    const { kind, word } = acting.value;

    return kind === 'remove'
        ? { title: `Remove “${word.word}”?`, confirm: 'Remove word', danger: true }
        : { title: `Make “${word.word}” a ${other(word.action)} word?`, confirm: `Change to ${other(word.action)}`, danger: false };
});

function submit(reason) {
    const { kind, word } = acting.value;
    const options = { preserveScroll: true, onSuccess: () => (acting.value = null) };

    if (kind === 'remove') {
        form.transform(() => ({ reason })).delete(`/admin/moderation-words/${word.id}`, options);
    } else {
        form.transform(() => ({ action: other(word.action), reason })).put(`/admin/moderation-words/${word.id}`, options);
    }
}
</script>

<template>
    <AdminLayout title="Moderation words" :subtitle="`${words.length} words · changes apply to the next post`">
        <form class="mb-6 rounded-lg border border-line bg-white p-4" @submit.prevent="add">
            <h2 class="mb-3 font-semibold">Add a word</h2>
            <div class="grid gap-3 sm:grid-cols-[2fr_1fr_1fr]">
                <label class="block text-sm text-muted">
                    Word or phrase
                    <input
                        v-model="addForm.word"
                        maxlength="80"
                        required
                        class="mt-1 block w-full rounded-md border border-line px-3 py-1.5 text-ink focus:border-brand focus:outline-none"
                    />
                    <span v-if="addForm.errors.word" class="mt-1 block text-sm text-danger">{{ addForm.errors.word }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Language
                    <select v-model="addForm.language" class="mt-1 block w-full rounded-md border border-line bg-white px-3 py-1.5 text-ink">
                        <option v-for="code in languages" :key="code" :value="code">{{ languageLabel[code] ?? code }}</option>
                    </select>
                    <span v-if="addForm.errors.language" class="mt-1 block text-sm text-danger">{{ addForm.errors.language }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Action
                    <select v-model="addForm.action" class="mt-1 block w-full rounded-md border border-line bg-white px-3 py-1.5 text-ink">
                        <option v-for="action in actions" :key="action" :value="action">{{ action }}</option>
                    </select>
                    <span v-if="addForm.errors.action" class="mt-1 block text-sm text-danger">{{ addForm.errors.action }}</span>
                </label>
            </div>
            <p class="mt-2 text-xs text-muted">A {{ addForm.action }} word {{ actionHelp[addForm.action] }}.</p>
            <label class="mt-3 block text-sm text-muted">
                Reason (kept in the audit log)
                <input
                    v-model="addForm.reason"
                    maxlength="255"
                    required
                    class="mt-1 block w-full rounded-md border border-line px-3 py-1.5 text-ink focus:border-brand focus:outline-none"
                />
                <span v-if="addForm.errors.reason" class="mt-1 block text-sm text-danger">{{ addForm.errors.reason }}</span>
            </label>
            <div class="mt-3 flex justify-end">
                <button
                    type="submit"
                    :disabled="addForm.processing || addForm.word.trim() === '' || addForm.reason.trim() === ''"
                    class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50"
                >Add word</button>
            </div>
        </form>

        <div class="mb-3 flex flex-wrap items-center gap-2">
            <input
                v-model="filter"
                type="search"
                placeholder="Find a word"
                class="w-full max-w-xs rounded-md border border-line bg-white px-3 py-1.5 text-sm focus:border-brand focus:outline-none"
            />
            <select v-model="language" class="rounded-md border border-line bg-white px-3 py-1.5 text-sm">
                <option value="all">All languages</option>
                <option v-for="code in languages" :key="code" :value="code">{{ languageLabel[code] ?? code }}</option>
            </select>
        </div>

        <EmptyState v-if="shown.length === 0" :message="words.length === 0 ? 'No moderation words yet.' : 'No word matches.'" />

        <table v-else class="w-full overflow-hidden rounded-lg border border-line bg-white text-sm">
            <thead class="bg-stone-50 text-left text-xs uppercase tracking-wide text-muted">
                <tr>
                    <th class="px-3 py-2">Word</th>
                    <th class="px-3 py-2">Language</th>
                    <th class="px-3 py-2">Action</th>
                    <th class="px-3 py-2"><span class="sr-only">Change</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="word in shown" :key="word.id" class="border-t border-line">
                    <td class="break-all px-3 py-2 font-medium">{{ word.word }}</td>
                    <td class="px-3 py-2 text-muted">{{ languageLabel[word.language] ?? word.language }}</td>
                    <td class="px-3 py-2"><Badge :tone="word.action === 'block' ? 'red' : 'amber'">{{ word.action }}</Badge></td>
                    <td class="whitespace-nowrap px-3 py-2 text-right">
                        <button
                            type="button"
                            class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft"
                            @click="acting = { kind: 'change', word }"
                        >Make {{ other(word.action) }}</button>
                        <button
                            type="button"
                            class="ml-2 rounded-md border border-line px-2 py-0.5 text-xs font-semibold text-danger hover:bg-danger-soft"
                            @click="acting = { kind: 'remove', word }"
                        >Remove</button>
                    </td>
                </tr>
            </tbody>
        </table>

        <ConfirmDialog
            :open="dialog !== null"
            :title="dialog?.title ?? ''"
            :confirm-label="dialog?.confirm ?? ''"
            :danger="dialog?.danger ?? false"
            with-reason
            reason-label="Reason (kept in the audit log)"
            reason-required
            :processing="form.processing"
            :error="form.errors.reason ?? form.errors.action ?? null"
            @confirm="submit"
            @cancel="acting = null"
        >
            <p v-if="acting?.kind === 'remove'" class="text-sm text-muted">Posts already held or flagged by this word stay as they are.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
