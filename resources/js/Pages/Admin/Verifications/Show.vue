<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import TextField from '../../../Components/TextField.vue';
import { idTypeLabel, rejectReasonLabel } from './labels.js';

const props = defineProps({
    user: { type: Object, required: true },
    verification: { type: Object, required: true },
    attempts: { type: Array, required: true },
    own_account: { type: Boolean, required: true },
    id_consent: { type: Object, default: null },
    reject_reasons: { type: Array, required: true },
    stored_identity: { type: Object, default: null },
    dormant: { type: Object, default: null },
});

const base = `/admin/verifications/${props.user.ulid}`;
const pending = computed(() => props.verification.status === 'pending');
const approveForm = useForm({ legal_name: '', birth_date: '' });
const rejectForm = useForm({ reason: '' });
const withReviewed = (data) => ({ ...data, verification_id: props.verification.id });
const rejecting = ref(null);

function approve() {
    approveForm.transform(withReviewed).post(`${base}/approve`, { preserveScroll: true });
}

function reject() {
    rejectForm.reason = rejecting.value;
    rejectForm.transform(withReviewed).post(`${base}/reject`, { preserveScroll: true, onFinish: () => (rejecting.value = null) });
}

const statusTone = { pending: 'amber', approved: 'green', rejected: 'red' };
</script>

<template>
    <AdminLayout :title="`Review — ${user.display_name ?? 'no profile name'}`" subtitle="Viewing this page is logged.">
        <div v-if="own_account" class="mb-4 rounded-md bg-stone-100 px-3 py-2 text-sm text-muted">
            Your own account — another staff member must review it.
        </div>

        <div class="grid gap-4 lg:grid-cols-[1fr_1fr_18rem]">
            <figure v-for="image in [{ url: verification.id_image_url, label: `ID photo (${idTypeLabel(verification.id_type)})` }, { url: verification.selfie_url, label: 'Selfie' }]" :key="image.label">
                <img v-if="image.url" :src="image.url" :alt="image.label" class="max-h-96 w-full rounded-lg border border-line bg-white object-contain" />
                <div v-else class="flex h-48 items-center justify-center rounded-lg border border-dashed border-line bg-white px-4 text-center text-sm text-muted">
                    {{ verification.images_purged ? 'Image deleted.' : 'Not shown for your own account.' }}
                </div>
                <figcaption class="mt-1 text-xs text-muted">{{ image.label }}</figcaption>
            </figure>

            <dl class="grid grid-cols-[auto_1fr] content-start gap-x-3 gap-y-1.5 rounded-lg border border-line bg-white p-3 text-sm">
                <dt class="text-muted">Status</dt>
                <dd><Badge :tone="statusTone[verification.status]">{{ verification.status }}</Badge></dd>
                <dt class="text-muted">Profile name</dt>
                <dd>{{ user.display_name ?? '—' }}</dd>
                <dt class="text-muted">Phone</dt>
                <dd>{{ user.phone }}</dd>
                <dt class="text-muted">Barangay</dt>
                <dd>{{ user.barangay ?? '—' }}</dd>
                <dt class="text-muted">Joined</dt>
                <dd><ManilaTime :value="user.joined_at" date-only /></dd>
                <dt class="text-muted">Submitted</dt>
                <dd><ManilaTime :value="verification.submitted_at" /></dd>
                <dt class="text-muted">ID consent</dt>
                <dd v-if="id_consent">v{{ id_consent.version }} given <ManilaTime :value="id_consent.given_at" /></dd>
                <dd v-else>Not recorded</dd>
                <dt class="text-muted">Earlier tries</dt>
                <dd>
                    <span v-if="attempts.length === 0">None</span>
                    <ul v-else>
                        <li v-for="(attempt, index) in attempts" :key="index">
                            <ManilaTime :value="attempt.submitted_at" date-only /> · {{ attempt.status }}<template v-if="attempt.reject_reason">: {{ rejectReasonLabel(attempt.reject_reason) }}</template>
                        </li>
                    </ul>
                </dd>
            </dl>
        </div>

        <section v-if="pending && !own_account" class="mt-5 rounded-lg border border-line bg-white p-4">
            <div v-if="stored_identity" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm">
                <p class="font-semibold">Re-verification — must match the ID approved before</p>
                <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                    <dt class="text-muted">Legal name</dt>
                    <dd>{{ stored_identity.legal_name ?? '—' }}</dd>
                    <dt class="text-muted">Birth date</dt>
                    <dd>{{ stored_identity.birth_date ?? '—' }}</dd>
                </dl>
                <p class="mt-1 text-xs text-muted">A different name or birth date is refused. Reject the check if the ID belongs to someone else.</p>
            </div>
            <div v-if="dormant" class="mb-4 rounded-md bg-caution-soft px-3 py-2 text-sm">
                <p class="font-semibold">
                    Dormant account, first ID check<template v-if="dormant.points !== null"> — holds {{ dormant.points.toLocaleString('en-PH') }} points</template>
                </p>
                <p class="mt-1 text-xs text-muted">Idle 90 days or more with no ID on file to compare. If approved, their cash-outs are held for staff review before they are sent.</p>
            </div>
            <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="approve">
                <TextField v-model="approveForm.legal_name" label="Legal name (as on the ID)" maxlength="120" required :error="approveForm.errors.legal_name" />
                <TextField v-model="approveForm.birth_date" label="Birth date" type="date" required :error="approveForm.errors.birth_date" />
                <div class="sm:col-span-2">
                    <button type="submit" :disabled="approveForm.processing" class="rounded-md bg-brand px-4 py-2 font-semibold text-white disabled:opacity-50">
                        Approve → ID verified
                    </button>
                    <p class="mt-1 text-xs text-muted">Under 18 on today's date in Manila is rejected as underage instead.</p>
                </div>
            </form>
            <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-line pt-4">
                <span class="text-sm text-muted">Reject:</span>
                <button
                    v-for="reason in reject_reasons"
                    :key="reason"
                    type="button"
                    class="rounded-md border border-line bg-white px-3 py-1.5 text-sm font-semibold hover:bg-danger-soft"
                    @click="rejecting = reason"
                >{{ rejectReasonLabel(reason) }}</button>
            </div>
        </section>

        <ConfirmDialog
            :open="rejecting !== null"
            :title="`Reject as “${rejectReasonLabel(rejecting)}”?`"
            confirm-label="Reject"
            danger
            :with-reason="false"
            :processing="rejectForm.processing"
            :error="rejectForm.errors.reason"
            @confirm="reject"
            @cancel="rejecting = null"
        >
            <p class="text-sm text-muted">The user is told the reason and can send a new ID check.</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
