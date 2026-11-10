<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { actionLabel, reasonLabel } from '../Reports/labels.js';

const props = defineProps({
    task: { type: Object, required: true },
    location: { type: Object, default: undefined },
    checkin: { type: Object, default: null },
    poster: { type: Object, default: null },
    worker: { type: Object, default: null },
    applications: { type: Array, required: true },
    photos: { type: Array, required: true },
    dispute: { type: Object, default: null },
    reports: { type: Array, required: true },
    ledger: { type: Array, default: null },
    chat_open: { type: Boolean, required: true },
    own_chat: { type: Boolean, required: true },
    can_remove: { type: Boolean, required: true },
    own_account: { type: Boolean, required: true },
});

const statusTone = { open: 'blue', assigned: 'amber', in_progress: 'amber', proof_submitted: 'amber', disputed: 'red', completed: 'green', cancelled: 'grey' };
const reportTone = { open: 'amber', dismissed: 'grey', actioned: 'green' };
const timelineLabels = {
    posted: 'Posted',
    accepted: 'Worker picked',
    started: 'Started',
    proof_submitted: 'Proof sent',
    disputed: 'Problem reported',
    completed: 'Completed',
    cancelled: 'Cancelled',
    removed: 'Deleted',
};
const photoLabels = { task: 'Task photos', before: 'Start photos', proof: 'Proof photos' };
const partyLabels = { poster: 'Poster', worker: 'Worker', platform: 'Platform fee', other: 'Other user' };

const label = (value) => value.replaceAll('_', ' ');
const meters = (value) => (value == null ? '—' : `${value} m`);
const openReports = computed(() => props.reports.filter((report) => report.status === 'open').length);
const photoGroups = computed(() =>
    Object.keys(photoLabels)
        .map((kind) => ({ kind, label: photoLabels[kind], photos: props.photos.filter((photo) => photo.kind === kind) }))
        .filter((group) => group.photos.length > 0),
);
const parties = computed(() => [
    { key: 'poster', label: 'Poster', person: props.poster },
    { key: 'worker', label: 'Worker', person: props.worker },
]);

const form = useForm({ reason: '' });
const confirming = ref(false);

function remove(reason) {
    form.transform(() => ({ reason })).post(`/admin/tasks/${props.task.ulid}/remove`, {
        preserveScroll: true,
        onSuccess: () => (confirming.value = false),
    });
}
</script>

<template>
    <AdminLayout :title="task.title" :subtitle="task.ulid">
        <div v-if="own_account" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            Your own account — another staff member must act.
        </div>

        <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
            <div class="min-w-0 space-y-4">
                <section class="rounded-lg border border-line bg-white p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge :tone="statusTone[task.status]">{{ label(task.status) }}</Badge>
                        <Badge v-if="task.moderation !== 'clean'" tone="amber">{{ task.moderation }}</Badge>
                        <Badge v-if="task.removed" tone="red">deleted</Badge>
                        <Badge v-if="task.checkin_flag" tone="amber">check-in flagged</Badge>
                        <span v-if="task.cancel_reason" class="text-sm text-muted">{{ label(task.cancel_reason) }}</span>
                        <span v-if="task.completed_by" class="text-sm text-muted">completed by {{ task.completed_by }}</span>
                    </div>
                    <p class="mt-2 text-sm whitespace-pre-line">{{ task.description }}</p>
                    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-muted">Points</dt>
                        <dd class="tabular-nums">{{ task.points }} (fee {{ task.fee }})</dd>
                        <dt class="text-muted">Category</dt>
                        <dd>{{ task.category ?? '—' }}</dd>
                        <dt class="text-muted">Barangay</dt>
                        <dd>{{ task.barangay ?? '—' }}</dd>
                        <dt class="text-muted">Applicants</dt>
                        <dd class="tabular-nums">{{ task.applicant_count }} · reopened {{ task.reopen_count }}×</dd>
                        <dt class="text-muted">Deadline</dt>
                        <dd><ManilaTime :value="task.deadline_at" /></dd>
                        <template v-if="task.auto_release_at">
                            <dt class="text-muted">Auto-release</dt>
                            <dd><ManilaTime :value="task.auto_release_at" /></dd>
                        </template>
                        <template v-if="checkin && (checkin.start_distance_m != null || checkin.proof_distance_m != null)">
                            <dt class="text-muted">Check-in distance</dt>
                            <dd class="tabular-nums">start {{ meters(checkin.start_distance_m) }} · proof {{ meters(checkin.proof_distance_m) }}</dd>
                        </template>
                        <template v-if="task.proof_note">
                            <dt class="text-muted">Proof note</dt>
                            <dd class="whitespace-pre-line">{{ task.proof_note }}</dd>
                        </template>
                    </dl>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Exact pin <span class="text-xs font-normal text-muted">· private, owner and admin only, every view logged</span></h3>
                    <p v-if="location === undefined" class="mt-1 text-sm text-muted">{{ own_account ? 'Not shown on your own task.' : 'Only an owner or admin can see the exact pin.' }}</p>
                    <p v-else-if="location === null" class="mt-1 text-sm text-muted">No pin stored.</p>
                    <dl v-else class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-muted">Coordinates</dt>
                        <dd class="tabular-nums select-all">{{ location.lat }}, {{ location.lng }}</dd>
                        <dt class="text-muted">Landmark</dt>
                        <dd>{{ location.landmark ?? '—' }}</dd>
                    </dl>
                </section>

                <section class="grid gap-4 md:grid-cols-2">
                    <article v-for="party in parties" :key="party.key" class="rounded-lg border border-line bg-white p-4">
                        <h3 class="font-semibold">{{ party.label }}</h3>
                        <p v-if="!party.person" class="mt-1 text-sm text-muted">No {{ party.key }} on the task.</p>
                        <template v-else>
                            <Link :href="`/admin/users/${party.person.ulid}`" class="mt-1 block font-semibold text-brand hover:underline">{{ party.person.display_name ?? 'Unnamed user' }}</Link>
                            <p class="text-sm text-muted">Tier {{ party.person.tier }} · {{ party.person.status }} · standing {{ party.person.standing ?? '—' }}</p>
                        </template>
                    </article>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Timeline</h3>
                    <ol class="mt-2 space-y-1 text-sm">
                        <li v-for="(value, key) in task.timeline" :key="key" class="flex gap-3">
                            <span class="w-32 shrink-0 text-muted">{{ timelineLabels[key] ?? key }}</span>
                            <ManilaTime :value="value" />
                        </li>
                    </ol>
                </section>

                <section v-if="photoGroups.length" class="rounded-lg border border-line bg-white p-4">
                    <div v-for="group in photoGroups" :key="group.kind" class="mb-3 last:mb-0">
                        <h3 class="font-semibold">{{ group.label }}</h3>
                        <p v-if="group.kind !== 'task'" class="text-xs text-muted">Opening a photo is logged.</p>
                        <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-5">
                            <a v-for="(photo, index) in group.photos" :key="photo.url" :href="photo.url" target="_blank" rel="noopener">
                                <img v-if="group.kind === 'task'" :src="photo.url" :alt="`${group.label} ${index + 1}`" class="aspect-square w-full rounded-md border border-line object-cover" />
                                <span v-else class="flex aspect-square w-full items-center justify-center rounded-md border border-line text-sm text-brand hover:bg-brand-soft">Photo {{ index + 1 }}</span>
                            </a>
                        </div>
                    </div>
                </section>

                <section class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Applications</h3>
                    <p v-if="applications.length === 0" class="mt-1 text-sm text-muted">None.</p>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="application in applications" :key="application.ulid" class="py-2 text-sm">
                            <div class="flex flex-wrap items-center gap-2">
                                <Badge>{{ label(application.status) }}</Badge>
                                <Badge v-if="application.shortlisted" tone="blue">shortlisted</Badge>
                                <Link v-if="application.worker" :href="`/admin/users/${application.worker.ulid}`" class="min-w-0 flex-1 truncate hover:underline">
                                    {{ application.worker.display_name ?? 'Unnamed user' }}
                                </Link>
                                <span class="ml-auto text-muted"><ManilaTime :value="application.created_at" /></span>
                            </div>
                            <p v-if="application.note" class="mt-1 whitespace-pre-line text-muted">{{ application.note }}</p>
                        </li>
                    </ul>
                </section>

                <section v-if="ledger" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Ledger</h3>
                    <p v-if="ledger.length === 0" class="mt-1 text-sm text-muted">No money has moved on this task.</p>
                    <div v-for="group in ledger" :key="group.group_ulid" class="mt-3 rounded-md border border-line">
                        <p class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2 text-sm">
                            <span class="font-semibold">{{ label(group.type) }}</span>
                            <span class="ml-auto text-muted"><ManilaTime :value="group.created_at" /></span>
                        </p>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="(leg, index) in group.legs" :key="index" class="border-b border-line last:border-0">
                                    <td class="px-3 py-1">{{ leg.user?.display_name ?? partyLabels[leg.party] }} <span class="text-muted">({{ partyLabels[leg.party] }})</span></td>
                                    <td class="px-3 py-1 text-muted">{{ label(leg.bucket) }}</td>
                                    <td class="px-3 py-1 text-right tabular-nums" :class="leg.amount < 0 ? 'text-danger' : ''">{{ leg.amount > 0 ? '+' : '' }}{{ leg.amount }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <aside class="space-y-4">
                <div v-if="can_remove" class="rounded-lg border border-line bg-white p-4">
                    <h3 class="font-semibold">Actions</h3>
                    <button type="button" class="mt-2 w-full rounded-md bg-danger px-3 py-1.5 text-sm font-semibold text-white" @click="confirming = true">Remove task</button>
                    <p class="mt-1 text-xs text-muted">Cancels the task and returns all {{ task.points }} points to the poster.</p>
                </div>

                <div class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Dispute</h3>
                    <p v-if="!dispute" class="mt-1 text-muted">None.</p>
                    <p v-else class="mt-1 flex flex-wrap items-center gap-2">
                        <Badge :tone="dispute.status === 'resolved' ? 'green' : 'amber'">{{ label(dispute.outcome ?? dispute.status) }}</Badge>
                        <Link :href="`/admin/disputes/${dispute.ulid}`" class="font-semibold text-brand hover:underline">Open the dispute</Link>
                    </p>
                </div>

                <div class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Reports</h3>
                    <p v-if="reports.length === 0" class="mt-1 text-muted">None.</p>
                    <template v-else>
                        <ul class="mt-1 space-y-1">
                            <li v-for="(report, index) in reports" :key="index" class="flex flex-wrap items-center gap-2">
                                <Badge :tone="reportTone[report.status]">{{ report.status === 'actioned' ? actionLabel(report.action_taken) : report.status }}</Badge>
                                <span>{{ reasonLabel(report.reason) }}</span>
                            </li>
                        </ul>
                        <Link :href="`/admin/reports/task/${task.ulid}`" class="mt-2 inline-block font-semibold text-brand hover:underline">
                            {{ openReports ? `Review ${openReports} open` : 'Open the report page' }}
                        </Link>
                    </template>
                </div>

                <div class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Chat</h3>
                    <template v-if="chat_open">
                        <Link :href="`/admin/tasks/${task.ulid}/chat`" class="mt-1 inline-block font-semibold text-brand hover:underline">Read the chat</Link>
                        <p class="text-xs text-muted">Opening it is logged.</p>
                    </template>
                    <p v-else-if="own_account" class="mt-1 text-muted">Not available on your own task.</p>
                    <p v-else-if="own_chat" class="mt-1 text-muted">Not available: your own account has a conversation on this task.</p>
                    <p v-else class="mt-1 text-muted">Readable only while a dispute or report is open, or for 30 days after a ruling.</p>
                </div>
            </aside>
        </div>

        <ConfirmDialog
            :open="confirming"
            title="Remove this task?"
            confirm-label="Remove task"
            danger
            reason-label="Reason (kept in the audit log)"
            reason-required
            :processing="form.processing"
            :error="form.errors.reason"
            @confirm="remove"
            @cancel="confirming = false"
        >
            <p class="text-sm text-muted">The task is cancelled, all {{ task.points }} points go back to the poster and applicants are told it was removed.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
