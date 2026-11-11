<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../Layouts/AdminLayout.vue';
import Badge from '../../../Components/Badge.vue';
import ManilaTime from '../../../Components/ManilaTime.vue';

const props = defineProps({
    staff: { type: Array, required: true },
    roles: { type: Array, required: true },
});

const form = useForm({ name: '', email: '', role: 'moderator', linked_user: '', reason: '' });

function add() {
    form.transform((data) => ({ ...data, linked_user: data.linked_user.trim() === '' ? null : data.linked_user.trim() })).post('/admin/staff', {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

const roleTone = { owner: 'blue', admin: 'green', moderator: 'grey' };
const input = 'mt-1 block w-full rounded-md border border-line px-2 py-1 text-ink focus:border-brand focus:outline-none';
</script>

<template>
    <AdminLayout title="Staff accounts" :subtitle="`${props.staff.filter((member) => member.active).length} active · owner only`">
        <div class="mb-6 overflow-x-auto rounded-lg border border-line bg-white">
            <table class="w-full text-sm">
                <thead class="bg-stone-50 text-left text-xs uppercase tracking-wide text-muted">
                    <tr>
                        <th class="px-3 py-2">Name</th>
                        <th class="px-3 py-2">Email</th>
                        <th class="px-3 py-2">Role</th>
                        <th class="px-3 py-2">Sign-in</th>
                        <th class="px-3 py-2">Linked app account</th>
                        <th class="px-3 py-2">Last sign-in</th>
                        <th class="px-3 py-2"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="member in props.staff" :key="member.id" class="border-t border-line align-middle" :class="member.active ? '' : 'text-muted'">
                        <td class="px-3 py-2 font-medium">
                            {{ member.name }}
                            <span v-if="member.is_self" class="ml-1 text-xs text-muted">(you)</span>
                        </td>
                        <td class="px-3 py-2">{{ member.email }}</td>
                        <td class="px-3 py-2"><Badge :tone="roleTone[member.role]">{{ member.role }}</Badge></td>
                        <td class="space-x-1 px-3 py-2">
                            <Badge v-if="!member.active" tone="red">inactive</Badge>
                            <Badge v-else-if="member.password_change_pending" tone="amber">temporary password</Badge>
                            <Badge v-else-if="!member.two_factor_confirmed" tone="amber">2FA not set up</Badge>
                            <Badge v-else tone="green">ready</Badge>
                        </td>
                        <td class="px-3 py-2">{{ member.linked_user?.display_name ?? '—' }}</td>
                        <td class="px-3 py-2"><ManilaTime v-if="member.last_login_at" :value="member.last_login_at" /><span v-else>never</span></td>
                        <td class="px-3 py-2 text-right">
                            <Link :href="`/admin/staff/${member.id}`" class="rounded-md border border-line px-2 py-0.5 text-xs font-semibold hover:bg-brand-soft">Manage</Link>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form class="max-w-3xl rounded-lg border border-line bg-white p-4" @submit.prevent="add">
            <h2 class="mb-1 font-semibold">Add a staff member</h2>
            <p class="mb-3 text-sm text-muted">They get a temporary password, shown once on the next page. At first sign-in they choose their own password and set up two-factor authentication.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block text-sm text-muted">
                    Name
                    <input v-model="form.name" maxlength="80" required :class="input" />
                    <span v-if="form.errors.name" class="mt-1 block text-sm text-danger">{{ form.errors.name }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Email
                    <input v-model="form.email" type="email" maxlength="191" required autocomplete="off" :class="input" />
                    <span v-if="form.errors.email" class="mt-1 block text-sm text-danger">{{ form.errors.email }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Role
                    <select v-model="form.role" :class="input">
                        <option v-for="role in props.roles" :key="role" :value="role">{{ role }}</option>
                    </select>
                    <span v-if="form.errors.role" class="mt-1 block text-sm text-danger">{{ form.errors.role }}</span>
                </label>
                <label class="block text-sm text-muted">
                    Their own app account (user ulid, optional)
                    <input v-model="form.linked_user" maxlength="26" :class="[input, 'font-mono']" />
                    <span v-if="form.errors.linked_user" class="mt-1 block text-sm text-danger">{{ form.errors.linked_user }}</span>
                </label>
            </div>
            <label class="mt-3 block text-sm text-muted">
                Reason (kept in the audit log)
                <input v-model="form.reason" maxlength="500" required :class="input" />
                <span v-if="form.errors.reason" class="mt-1 block text-sm text-danger">{{ form.errors.reason }}</span>
            </label>
            <div class="mt-3 flex justify-end">
                <button type="submit" :disabled="form.processing" class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50">Add staff member</button>
            </div>
        </form>
    </AdminLayout>
</template>
