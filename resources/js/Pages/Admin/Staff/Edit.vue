<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';
import TemporaryPassword from '../../../Components/TemporaryPassword.vue';

const props = defineProps({
    member: { type: Object, required: true },
    roles: { type: Array, required: true },
});

const role = ref(props.member.role);
const linkedUser = ref(props.member.linked_user?.ulid ?? '');
const pending = ref(null);
const form = useForm({});

const base = computed(() => `/admin/staff/${props.member.id}`);

function ask(action) {
    const name = props.member.name;
    const actions = {
        role: { method: 'put', url: base.value, body: { role: role.value }, title: `Make ${name} ${role.value}?`, confirm: 'Change role', danger: false },
        link: { method: 'put', url: base.value, body: { linked_user: linkedUser.value.trim() || null }, title: linkedUser.value.trim() ? `Link this app account to ${name}?` : `Unlink ${name}'s app account?`, confirm: 'Save', danger: false },
        deactivate: { method: 'post', url: `${base.value}/deactivate`, body: {}, title: `Deactivate ${name}?`, confirm: 'Deactivate', danger: true },
        reactivate: { method: 'post', url: `${base.value}/reactivate`, body: {}, title: `Reactivate ${name}?`, confirm: 'Reactivate', danger: false },
        twoFactor: { method: 'post', url: `${base.value}/reset-two-factor`, body: {}, title: `Reset ${name}'s two-factor authentication?`, confirm: 'Reset 2FA', danger: true },
        password: { method: 'post', url: `${base.value}/password`, body: {}, title: `Set a new temporary password for ${name}?`, confirm: 'Reset password', danger: true },
    };
    form.clearErrors();
    pending.value = { key: action, ...actions[action] };
}

function submit(reason) {
    const { method, url, body } = pending.value;

    form.transform(() => ({ ...body, reason }))[method](url, {
        preserveScroll: true,
        onSuccess: () => {
            pending.value = null;
        },
    });
}

const firstError = computed(() => Object.values(form.errors)[0] ?? null);
const input = 'block w-full rounded-md border border-line px-2 py-1 text-ink focus:border-brand focus:outline-none disabled:bg-stone-50 disabled:text-muted';
const button = 'rounded-md border border-line px-3 py-1 text-sm font-semibold hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
    <AdminLayout :title="props.member.name" :subtitle="props.member.email">
        <TemporaryPassword />

        <p class="mb-4 text-sm"><Link href="/admin/staff" class="text-brand underline-offset-2 hover:underline">← All staff</Link></p>

        <dl class="mb-6 grid max-w-3xl gap-x-6 gap-y-2 rounded-lg border border-line bg-white p-4 text-sm sm:grid-cols-[10rem_1fr]">
            <dt class="text-muted">Status</dt>
            <dd class="space-x-1">
                <Badge :tone="props.member.active ? 'green' : 'red'">{{ props.member.active ? 'active' : 'inactive' }}</Badge>
                <Badge v-if="props.member.password_change_pending" tone="amber">temporary password</Badge>
                <Badge :tone="props.member.two_factor_confirmed ? 'green' : 'amber'">{{ props.member.two_factor_confirmed ? '2FA on' : '2FA not set up' }}</Badge>
            </dd>
            <dt class="text-muted">Last sign-in</dt>
            <dd><ManilaTime v-if="props.member.last_login_at" :value="props.member.last_login_at" /><span v-else>never</span></dd>
            <dt class="text-muted">Added</dt>
            <dd><ManilaTime v-if="props.member.created_at" :value="props.member.created_at" /></dd>
        </dl>

        <section class="mb-6 max-w-3xl rounded-lg border border-line bg-white p-4">
            <h2 class="mb-3 font-semibold">Role</h2>
            <div class="flex flex-wrap items-end gap-3">
                <label class="block text-sm text-muted">
                    Role
                    <select v-model="role" :disabled="props.member.is_self" :class="[input, 'mt-1 w-40']">
                        <option v-for="option in props.roles" :key="option" :value="option">{{ option }}</option>
                    </select>
                </label>
                <button type="button" :class="button" :disabled="props.member.is_self || role === props.member.role" @click="ask('role')">Change role</button>
            </div>
            <p v-if="props.member.is_self" class="mt-2 text-sm text-muted">Your own role — another owner must change it.</p>
        </section>

        <section class="mb-6 max-w-3xl rounded-lg border border-line bg-white p-4">
            <h2 class="mb-1 font-semibold">Linked app account</h2>
            <p class="mb-3 text-sm text-muted">
                The app account this staff member uses themselves. They can't act on it, on its tasks or its money.
                <template v-if="props.member.linked_user">Now: {{ props.member.linked_user.display_name }}.</template>
            </p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="block min-w-64 flex-1 text-sm text-muted">
                    User ulid (empty to unlink)
                    <input v-model="linkedUser" maxlength="26" :disabled="props.member.is_self && props.member.linked_user !== null" :class="[input, 'mt-1 font-mono']" />
                </label>
                <button
                    type="button"
                    :class="button"
                    :disabled="(props.member.is_self && props.member.linked_user !== null) || linkedUser.trim() === (props.member.linked_user?.ulid ?? '')"
                    @click="ask('link')"
                >Save</button>
            </div>
            <p v-if="props.member.is_self && props.member.linked_user" class="mt-2 text-sm text-muted">Your own link — another owner must change it.</p>
        </section>

        <section class="max-w-3xl rounded-lg border border-line bg-white p-4">
            <h2 class="mb-3 font-semibold">Access</h2>
            <div class="flex flex-wrap gap-3">
                <button v-if="props.member.active" type="button" :class="[button, 'text-danger']" @click="ask('deactivate')">Deactivate</button>
                <button v-else type="button" :class="button" @click="ask('reactivate')">Reactivate</button>
                <button type="button" :class="button" @click="ask('twoFactor')">Reset 2FA</button>
                <button type="button" :class="button" :disabled="props.member.is_self" @click="ask('password')">Reset password</button>
            </div>
            <p class="mt-2 text-sm text-muted">Deactivating signs them out at once. The last active owner can't be deactivated or demoted.</p>
        </section>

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
            <p v-if="pending?.key === 'password'" class="text-sm text-muted">Their old password stops working. The new one is shown once, here, after you confirm.</p>
            <p v-else-if="pending?.key === 'twoFactor'" class="text-sm text-muted">{{ props.member.is_self ? 'You are signed out at once and set up two-factor authentication again after signing in.' : 'They are signed out at once and set up two-factor authentication again after signing in.' }}</p>
        </ConfirmDialog>
    </AdminLayout>
</template>
