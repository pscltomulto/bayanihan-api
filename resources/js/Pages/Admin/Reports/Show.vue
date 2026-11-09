<script setup>
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { actionLabel, reasonLabel } from './labels.js';

const props = defineProps({
    type: { type: String, required: true },
    target: { type: Object, required: true },
    reports: { type: Array, required: true },
    open_count: { type: Number, required: true },
    own_account: { type: Boolean, required: true },
});

const titles = { task: 'Reported task', user: 'Reported user', chat_message: 'Reported chat message', rating: 'Reported rating' };
const heldTask = computed(() => props.type === 'task' && props.target.moderation === 'held');
const title = computed(() => (heldTask.value ? 'Held task' : titles[props.type]));

const abilities = computed(() => usePage().props.auth?.staff?.abilities ?? []);

const actions = computed(() => {
    if (props.own_account) {
        return [];
    }

    const list = [];
    const base = `/admin/tasks/${props.target.ulid}`;

    if (props.type === 'task' && !props.target.removed) {
        if (props.target.moderation === 'held') {
            list.push({ key: 'approve', label: 'Approve into the feed', url: `${base}/approve`, hint: 'The task appears in the feed.' });
        }

        if (props.target.moderation !== 'hidden') {
            list.push({ key: 'hide', label: heldTask.value ? 'Reject (keep hidden)' : 'Hide task', url: `${base}/hide`, danger: true, hint: 'The task leaves the feed. Its parties still see it; escrow is untouched.' });
        } else {
            list.push({ key: 'restore', label: 'Restore task', url: `${base}/restore`, hint: 'The task returns to the feed and its open reports are dismissed.' });
        }
    }

    if (props.type === 'user' && props.target.status !== 'closed') {
        const user = `/admin/users/${props.target.ulid}`;

        if (abilities.value.includes('users.warn')) {
            list.push({ key: 'warn', label: 'Warn user', url: `${user}/warn`, field: 'message', fieldLabel: 'Message to the user (up to 300 characters, plain text)', hint: 'The user gets an in-app notice and a push with your message. Open reports on this user are marked warned.' });
        }

        if (props.target.status === 'active' && abilities.value.includes('users.suspend')) {
            list.push({ key: 'suspend', label: 'Suspend user', url: `${user}/suspend`, danger: true, hint: 'Their open tasks are removed and refunded and their pending applications withdrawn. Tasks already assigned stay as they are — check them on the user page. Open reports on this user are marked suspended.' });
        }
    }

    if (props.open_count > 0 && !(props.type === 'task' && props.target.moderation === 'hidden')) {
        list.push({ key: 'dismiss', label: 'Dismiss reports', url: `/admin/reports/${props.type}/${props.target.ulid}/dismiss`, hint: 'Every open report on this item is closed with no action.' });
    }

    return list;
});

const form = useForm({});
const pending = ref(null);
const pendingField = computed(() => pending.value?.field ?? 'reason');

function run(text) {
    const userAction = pending.value.key === 'warn' || pending.value.key === 'suspend';
    const payload = { [pendingField.value]: text, ...(userAction ? { report_type: props.type, report_target: props.target.ulid } : {}) };

    form.transform(() => payload).post(pending.value.url, { preserveScroll: true, onSuccess: () => (pending.value = null) });
}

const statusTone = { open: 'amber', dismissed: 'grey', actioned: 'green' };
</script>

<template>
    <AdminLayout :title="title" :subtitle="`${open_count} open report${open_count === 1 ? '' : 's'} · reporters are never told the outcome`">
        <div v-if="own_account" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            Your own account — another staff member must act.
        </div>

        <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
            <div class="space-y-4">
                <section class="rounded-lg border border-line bg-white p-4">
                    <template v-if="type === 'task'">
                        <div class="flex flex-wrap items-center gap-2">
                            <Badge :tone="target.moderation === 'clean' ? 'green' : 'amber'">{{ target.moderation }}</Badge>
                            <Badge>{{ target.status }}</Badge>
                            <Badge v-if="target.removed" tone="red">removed</Badge>
                        </div>
                        <h2 class="mt-2 font-semibold"><Link :href="`/admin/tasks/${target.ulid}`" class="hover:underline">{{ target.title }}</Link></h2>
                        <p class="mt-1 text-sm whitespace-pre-line">{{ target.description }}</p>
                        <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                            <dt class="text-muted">Points</dt>
                            <dd>{{ target.points }}</dd>
                            <dt class="text-muted">Category</dt>
                            <dd>{{ target.category ?? '—' }}</dd>
                            <dt class="text-muted">Barangay</dt>
                            <dd>{{ target.barangay ?? '—' }}</dd>
                            <dt class="text-muted">Poster</dt>
                            <dd>{{ target.poster?.display_name ?? '—' }}</dd>
                            <dt class="text-muted">Worker</dt>
                            <dd>{{ target.worker?.display_name ?? '—' }}</dd>
                            <dt class="text-muted">Posted</dt>
                            <dd><ManilaTime :value="target.created_at" /></dd>
                        </dl>
                        <div v-if="target.photos.length" class="mt-3 grid grid-cols-3 gap-2 sm:grid-cols-5">
                            <a v-for="(url, index) in target.photos" :key="url" :href="url" target="_blank" rel="noopener">
                                <img :src="url" :alt="`Task photo ${index + 1}`" class="aspect-square w-full rounded-md border border-line object-cover" />
                            </a>
                        </div>
                    </template>

                    <template v-else-if="type === 'user'">
                        <div class="flex items-center gap-3">
                            <img v-if="target.photo_url" :src="target.photo_url" alt="" class="size-12 rounded-full border border-line object-cover" />
                            <div>
                                <h2 class="font-semibold">{{ target.display_name ?? 'Unnamed user' }}</h2>
                                <p class="text-sm text-muted">Tier {{ target.tier }} · {{ target.status }} · joined <ManilaTime :value="target.joined_at" /></p>
                            </div>
                        </div>
                        <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                            <dt class="text-muted">Standing</dt>
                            <dd>{{ target.standing ?? '—' }}</dd>
                            <dt class="text-muted">Reports received</dt>
                            <dd>{{ target.reports_received ?? 0 }}</dd>
                        </dl>
                        <Link :href="`/admin/users/${target.ulid}`" class="mt-3 inline-block text-sm font-semibold text-brand hover:underline">Open the user page</Link>
                    </template>

                    <template v-else-if="type === 'chat_message'">
                        <p class="text-sm text-muted">In the chat of “<Link :href="`/admin/tasks/${target.task.ulid}`" class="hover:underline">{{ target.task.title }}</Link>”</p>
                        <ol v-if="target.context" class="mt-3 space-y-2">
                            <li
                                v-for="line in target.context"
                                :key="line.ulid"
                                class="rounded-md border px-3 py-2 text-sm"
                                :class="line.reported ? 'border-danger bg-danger-soft' : 'border-line'"
                            >
                                <p class="text-xs text-muted">
                                    {{ line.side }} · <ManilaTime :value="line.created_at" />
                                    <Badge v-if="line.flagged" tone="amber">flagged</Badge>
                                </p>
                                <p class="whitespace-pre-line">{{ line.image ? '(photo)' : line.body }}</p>
                            </li>
                        </ol>
                        <template v-else>
                            <p class="mt-3 rounded-md border border-line px-3 py-2 text-sm whitespace-pre-line">{{ target.message.image ? '(photo)' : target.message.body }}</p>
                            <p class="mt-1 text-xs text-muted">{{ own_account ? 'The surrounding chat is not shown on your own account.' : 'The surrounding chat is shown only while a report is open.' }}</p>
                        </template>
                    </template>

                    <template v-else-if="type === 'rating'">
                        <p class="text-sm text-muted">On “<Link :href="`/admin/tasks/${target.task.ulid}`" class="hover:underline">{{ target.task.title }}</Link>” · <ManilaTime :value="target.created_at" /></p>
                        <h2 class="mt-2 font-semibold">{{ target.stars }} of 5 stars</h2>
                        <p class="mt-1 text-sm">From {{ target.from?.display_name ?? '—' }} to {{ target.to?.display_name ?? '—' }}</p>
                        <p class="mt-2 text-sm whitespace-pre-line">{{ target.comment ?? 'No comment.' }}</p>
                        <Badge v-if="!target.visible" class="mt-2">not visible yet</Badge>
                    </template>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Reports</h3>
                    <p v-if="reports.length === 0" class="mt-1 text-sm text-muted">No reports. This task was held by the keyword filter.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="(report, index) in reports" :key="index" class="py-2 text-sm">
                            <div class="flex flex-wrap items-center gap-2">
                                <Badge :tone="statusTone[report.status]">{{ report.status === 'actioned' ? actionLabel(report.action_taken) : report.status }}</Badge>
                                <span class="font-semibold">{{ reasonLabel(report.reason) }}</span>
                                <span class="text-muted">reporter tier {{ report.reporter_tier ?? '—' }} · <ManilaTime :value="report.created_at" /></span>
                            </div>
                            <p v-if="report.details" class="mt-1 whitespace-pre-line">{{ report.details }}</p>
                        </li>
                    </ul>
                </section>
            </div>

            <aside class="space-y-2">
                <div v-if="actions.length" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Decide</h3>
                    <div class="mt-2 flex flex-col gap-2">
                        <button
                            v-for="action in actions"
                            :key="action.key"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm font-semibold"
                            :class="action.danger ? 'bg-danger text-white' : 'border border-line hover:bg-brand-soft'"
                            @click="pending = action"
                        >{{ action.label }}</button>
                    </div>
                </div>
                <Link href="/admin/reports" class="block text-sm text-muted hover:underline">Back to the queue</Link>
            </aside>
        </div>

        <ConfirmDialog
            :open="pending !== null"
            :title="pending ? `${pending.label}?` : ''"
            :confirm-label="pending?.label ?? 'Confirm'"
            :danger="pending?.danger ?? false"
            :reason-label="pending?.fieldLabel ?? 'Reason (kept in the audit log)'"
            reason-required
            :processing="form.processing"
            :error="form.errors[pendingField]"
            @confirm="run"
            @cancel="pending = null"
        >
            <p class="text-sm text-muted">{{ pending?.hint }}</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
