<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import { outcomeLabel, reasonLabel, statusLabel } from './labels.js';

const props = defineProps({
    dispute: { type: Object, required: true },
    task: { type: Object, required: true },
    chat: { type: Array, default: null },
    can_resolve: { type: Boolean, required: true },
    own_account: { type: Boolean, required: true },
    outcomes: { type: Array, required: true },
    split_fee: { type: Object, default: null },
});

const resolved = computed(() => props.dispute.status === 'resolved');
const showForm = computed(() => props.can_resolve && !resolved.value);
const sides = [
    { key: 'poster', label: 'Poster', person: props.task.poster },
    { key: 'worker', label: 'Worker', person: props.task.worker },
];
const evidenceOf = (side) => props.dispute.evidence.filter((item) => item.side === side);
const photosOf = (kind) => props.task.photos.filter((photo) => photo.kind === kind);
const timelineLabels = {
    posted: 'Posted',
    accepted: 'Worker picked',
    started: 'Started',
    proof_submitted: 'Proof sent',
    disputed: 'Problem reported',
    completed: 'Completed',
    cancelled: 'Cancelled',
};

const form = useForm({ outcome: '', worker_share: null, note: '', internal_reason: '' });
const confirming = ref(false);

function splitFee(share) {
    const rule = props.split_fee ?? { rate_percent: 0, min: 0 };

    return Math.min(share, Math.max(Math.floor((share * rule.rate_percent) / 100), rule.min));
}

const preview = computed(() => {
    const points = props.task.points;

    if (form.outcome === 'release_worker') {
        return { worker: points - props.task.fee, fee: props.task.fee, poster: 0 };
    }

    if (form.outcome === 'refund_poster') {
        return { worker: 0, fee: 0, poster: points };
    }

    const share = Number(form.worker_share);

    if (form.outcome === 'split' && Number.isInteger(share) && share >= 1 && share < points) {
        const fee = splitFee(share);

        return { worker: share - fee, fee, poster: points - share };
    }

    return null;
});

function submit() {
    form.transform((data) => ({
        outcome: data.outcome,
        note: data.note,
        ...(data.outcome === 'split' ? { worker_share: data.worker_share } : {}),
        ...(data.internal_reason.trim() !== '' ? { internal_reason: data.internal_reason } : {}),
    })).post(`/admin/disputes/${props.dispute.ulid}/resolve`, {
        preserveScroll: true,
        onFinish: () => (confirming.value = false),
    });
}

const statusTone = { awaiting_response: 'amber', open: 'blue', resolved: 'green' };
</script>

<template>
    <AdminLayout :title="`Dispute — ${task.title}`" subtitle="Viewing this page is logged.">
        <div v-if="own_account" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            Your own account — another staff member must act.
        </div>

        <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
            <div class="space-y-4">
                <section class="rounded-lg border border-line bg-white p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge :tone="statusTone[dispute.status]">{{ statusLabel(dispute.status) }}</Badge>
                        <Badge v-if="dispute.overdue" tone="red">Overdue</Badge>
                        <span class="text-sm text-muted">{{ reasonLabel(dispute.reason) }} · reported by the {{ dispute.opened_by }}</span>
                    </div>
                    <h2 class="mt-2 font-semibold"><Link :href="`/admin/tasks/${task.ulid}`" class="hover:underline">{{ task.title }}</Link></h2>
                    <p class="mt-1 text-sm whitespace-pre-line">{{ task.description }}</p>
                    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                        <dt class="text-muted">Points</dt>
                        <dd>{{ task.points }} (fee {{ task.fee }})</dd>
                        <dt class="text-muted">Category</dt>
                        <dd>{{ task.category ?? '—' }}</dd>
                        <dt class="text-muted">Barangay</dt>
                        <dd>{{ task.barangay ?? '—' }}</dd>
                        <dt class="text-muted">Poster</dt>
                        <dd>{{ task.poster?.display_name ?? '—' }}</dd>
                        <dt class="text-muted">Worker</dt>
                        <dd>{{ task.worker?.display_name ?? 'No worker on the task' }}</dd>
                        <dt class="text-muted">Check-in</dt>
                        <dd>
                            start {{ task.checkin.start_distance_m ?? '—' }} m · proof {{ task.checkin.proof_distance_m ?? '—' }} m
                            <Badge v-if="task.checkin.flagged" tone="amber">flagged</Badge>
                        </dd>
                    </dl>
                </section>

                <section v-if="own_account" class="rounded-lg border border-line bg-white p-4 text-sm text-muted">
                    Statements, evidence, work photos and the chat are not shown on your own account's dispute.
                </section>
                <template v-else>
                    <section class="grid gap-4 md:grid-cols-2">
                        <article v-for="side in sides" :key="side.key" class="rounded-lg border border-line bg-white p-4">
                            <h3 class="font-semibold">{{ side.label }}<span class="font-normal text-muted"> · {{ side.person?.display_name ?? '—' }}</span></h3>
                            <p v-if="side.key === 'poster'" class="mt-2 text-sm whitespace-pre-line">{{ dispute.statement_poster ?? 'No statement.' }}</p>
                            <p v-else class="mt-2 text-sm whitespace-pre-line">{{ dispute.statement_worker ?? 'No statement yet.' }}</p>
                            <p v-if="side.key !== dispute.opened_by && dispute.status === 'awaiting_response'" class="mt-1 text-xs text-muted">
                                Can answer until <ManilaTime :value="dispute.response_due_at" />
                            </p>
                            <div v-if="evidenceOf(side.key).length" class="mt-3 grid grid-cols-3 gap-2">
                                <a v-for="item in evidenceOf(side.key)" :key="item.ulid" :href="item.url" target="_blank" rel="noopener">
                                    <img :src="item.url" :alt="`${side.label} evidence`" class="aspect-square w-full rounded-md border border-line object-cover" />
                                </a>
                            </div>
                        </article>
                    </section>

                    <section class="rounded-lg border border-line bg-white p-4">
                        <h3 class="font-semibold">Work photos</h3>
                        <p v-if="task.proof_note" class="mt-1 text-sm">Worker's note: {{ task.proof_note }}</p>
                        <div v-for="kind in [{ key: 'before', label: 'At the start' }, { key: 'proof', label: 'Proof' }]" :key="kind.key" class="mt-3">
                            <p class="text-xs text-muted">{{ kind.label }}</p>
                            <p v-if="photosOf(kind.key).length === 0" class="text-sm text-muted">None.</p>
                            <div v-else class="mt-1 grid grid-cols-4 gap-2">
                                <a v-for="photo in photosOf(kind.key)" :key="photo.url" :href="photo.url" target="_blank" rel="noopener">
                                    <img :src="photo.url" :alt="kind.label" class="aspect-square w-full rounded-md border border-line object-cover" />
                                </a>
                            </div>
                        </div>
                    </section>

                    <section class="rounded-lg border border-line bg-white p-4">
                        <h3 class="font-semibold">Chat</h3>
                        <p v-if="chat === null" class="mt-1 text-sm text-muted">The chat is no longer available 30 days after the ruling.</p>
                        <p v-else-if="chat.length === 0" class="mt-1 text-sm text-muted">No messages.</p>
                        <ol v-else class="mt-2 max-h-[28rem] space-y-1.5 overflow-y-auto text-sm">
                            <li
                                v-for="message in chat"
                                :key="message.ulid"
                                class="rounded-md px-2 py-1"
                                :class="[message.side === 'system' ? 'bg-stone-50 text-muted italic' : '', message.flagged ? 'bg-caution-soft' : '']"
                            >
                                <span class="text-xs text-muted"><ManilaTime :value="message.created_at" /> · {{ message.side }}</span>
                                <Badge v-if="message.flagged" tone="amber">flagged</Badge>
                                <span class="block whitespace-pre-line">{{ message.image ? '(photo)' : message.body }}</span>
                            </li>
                        </ol>
                    </section>
                </template>
            </div>

            <aside class="space-y-4">
                <section class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Timeline</h3>
                    <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <template v-for="(at, key) in task.timeline" :key="key">
                            <dt class="text-muted">{{ timelineLabels[key] ?? key }}</dt>
                            <dd><ManilaTime :value="at" /></dd>
                        </template>
                        <dt class="text-muted">Decision due</dt>
                        <dd><ManilaTime :value="dispute.decision_due_at" /></dd>
                    </dl>
                </section>

                <section v-if="resolved" class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Ruling</h3>
                    <p class="mt-1">
                        {{ outcomeLabel(dispute.outcome) }}<template v-if="dispute.outcome === 'split'">: {{ dispute.worker_share }} to the worker</template>
                    </p>
                    <p class="mt-1 whitespace-pre-line">{{ dispute.admin_note }}</p>
                    <p class="mt-1 text-xs text-muted">{{ dispute.resolved_by ?? 'Staff' }} · <ManilaTime :value="dispute.resolved_at" /></p>
                </section>

                <section v-else-if="showForm" class="rounded-lg border border-line bg-white p-4 text-sm">
                    <h3 class="font-semibold">Rule on this dispute</h3>
                    <p v-if="!dispute.ready" class="mt-1 text-muted">
                        The other side can answer until <ManilaTime :value="dispute.response_due_at" />.
                    </p>
                    <form v-else class="mt-2 space-y-3" @submit.prevent="confirming = true">
                        <fieldset class="space-y-1">
                            <label v-for="outcome in outcomes" :key="outcome" class="flex items-center gap-2">
                                <input v-model="form.outcome" type="radio" name="outcome" :value="outcome" :disabled="outcome !== 'refund_poster' && !task.worker" />
                                {{ outcomeLabel(outcome) }}
                            </label>
                            <span v-if="form.errors.outcome" class="block text-danger">{{ form.errors.outcome }}</span>
                        </fieldset>
                        <label v-if="form.outcome === 'split'" class="block text-muted">
                            Worker's share (1–{{ task.points - 1 }})
                            <input
                                v-model.number="form.worker_share"
                                type="number"
                                min="1"
                                :max="task.points - 1"
                                step="1"
                                required
                                class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                            />
                            <span v-if="form.errors.worker_share" class="mt-1 block text-danger">{{ form.errors.worker_share }}</span>
                        </label>
                        <dl v-if="preview" class="grid grid-cols-[1fr_auto] gap-x-3 rounded-md bg-stone-50 p-2">
                            <dt class="text-muted">Worker gets</dt>
                            <dd class="text-right font-semibold">{{ preview.worker }}</dd>
                            <dt class="text-muted">Fee</dt>
                            <dd class="text-right">{{ preview.fee }}</dd>
                            <dt class="text-muted">Poster gets back</dt>
                            <dd class="text-right font-semibold">{{ preview.poster }}</dd>
                        </dl>
                        <label class="block text-muted">
                            Note to both sides (10–1,000 characters)
                            <textarea
                                v-model="form.note"
                                rows="4"
                                minlength="10"
                                maxlength="1000"
                                required
                                class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                            />
                            <span v-if="form.errors.note" class="mt-1 block text-danger">{{ form.errors.note }}</span>
                        </label>
                        <label class="block text-muted">
                            Internal reason (optional, audit log only)
                            <textarea
                                v-model="form.internal_reason"
                                rows="2"
                                maxlength="500"
                                class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-ink focus:border-brand focus:outline-none"
                            />
                            <span v-if="form.errors.internal_reason" class="mt-1 block text-danger">{{ form.errors.internal_reason }}</span>
                        </label>
                        <button type="submit" :disabled="form.processing || !form.outcome" class="w-full rounded-md bg-brand px-4 py-2 font-semibold text-white disabled:opacity-50">
                            Rule
                        </button>
                    </form>
                </section>

                <p v-else-if="!can_resolve && !own_account" class="text-sm text-muted">Only an owner or admin can rule on a dispute.</p>
            </aside>
        </div>

        <ConfirmDialog
            :open="confirming"
            :title="`${outcomeLabel(form.outcome)}?`"
            confirm-label="Rule"
            :with-reason="false"
            :processing="form.processing"
            @confirm="submit"
            @cancel="confirming = false"
        >
            <p v-if="preview" class="text-sm text-muted">
                Worker gets {{ preview.worker }}, fee {{ preview.fee }}, poster gets back {{ preview.poster }}. Both sides see your note. This can't be undone.
            </p>
        </ConfirmDialog>
    </AdminLayout>
</template>
