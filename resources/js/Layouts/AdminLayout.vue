<script setup>
import { computed } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import FlashBanner from '../Components/FlashBanner.vue';

const props = defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
});

const page = usePage();
const staff = computed(() => page.props.auth?.staff ?? null);
const counts = computed(() => page.props.queueCounts ?? {});

const groups = [
    { label: 'Overview', items: [{ label: 'Dashboard', href: '/admin', ability: 'dashboard' }] },
    {
        label: 'Queues',
        items: [
            { label: 'ID verification', href: '/admin/verifications', ability: 'verifications.review', count: 'verifications' },
            { label: 'Disputes', href: '/admin/disputes', ability: 'disputes.view', count: 'disputes' },
            { label: 'Reports & held', href: '/admin/reports', ability: 'reports.moderate', count: 'reports' },
            { label: 'Fraud flags', href: '/admin/fraud-flags', ability: 'fraud.manage', count: 'fraud_flags' },
        ],
    },
    { label: 'Records', items: [{ label: 'Users', href: '/admin/users', ability: 'users.view' }] },
    {
        label: 'Money',
        items: [
            { label: 'Ledger', href: '/admin/ledger', ability: 'money.view' },
            { label: 'Cash-ins', href: '/admin/cash-ins', ability: 'money.view' },
            { label: 'Cash-outs', href: '/admin/cash-outs', ability: 'money.view' },
            { label: 'Settlements', href: '/admin/settlements', ability: 'money.view' },
            { label: 'Adjustments', href: '/admin/adjustments', ability: 'adjustments.request' },
        ],
    },
    {
        label: 'Reference data',
        items: [
            { label: 'Moderation words', href: '/admin/moderation-words', ability: 'moderation_words.edit' },
            { label: 'Categories', href: '/admin/categories', ability: 'reference_data.edit' },
            { label: 'Barangays', href: '/admin/barangays', ability: 'reference_data.edit' },
        ],
    },
    {
        label: 'Staff',
        items: [
            { label: 'Staff accounts', href: '/admin/staff', ability: 'staff.manage' },
            { label: 'Settings', href: '/admin/settings', ability: 'settings.view' },
            { label: 'Audit log', href: '/admin/logs', ability: 'logs.view' },
        ],
    },
    {
        label: 'System',
        items: [
            { label: 'Queues (Horizon)', href: '/horizon', ability: 'ops.view', external: true },
            { label: 'Performance (Pulse)', href: '/pulse', ability: 'ops.view', external: true },
        ],
    },
];

const menu = computed(() => {
    const abilities = staff.value?.abilities ?? [];

    return groups
        .map((group) => ({ ...group, items: group.items.filter((item) => abilities.includes(item.ability)) }))
        .filter((group) => group.items.length > 0);
});

function isActive(href) {
    const path = page.url.split('?')[0];

    return href === '/admin' ? path === '/admin' : path === href || path.startsWith(`${href}/`);
}

function signOut() {
    router.post('/admin/logout');
}

const roleLabel = computed(() => (staff.value ? staff.value.role.charAt(0).toUpperCase() + staff.value.role.slice(1) : ''));
</script>

<template>
    <Head :title="props.title" />
    <div class="flex min-h-screen flex-col">
        <header class="flex flex-wrap items-center gap-3 bg-brand px-4 py-2.5 text-white sm:px-6">
            <Link href="/admin" class="font-bold tracking-wide">Bayanihan Admin</Link>
            <span class="flex-1" />
            <span v-if="staff" class="text-sm opacity-90">{{ staff.name }} · {{ roleLabel }}</span>
            <button type="button" class="text-sm underline-offset-2 hover:underline" @click="signOut">Sign out</button>
        </header>
        <div class="grid flex-1 md:grid-cols-[13rem_1fr]">
            <nav class="flex flex-wrap gap-1 border-b border-line bg-white p-2 md:block md:border-r md:border-b-0" aria-label="Console">
                <div v-for="group in menu" :key="group.label" class="contents md:block">
                    <div class="mx-2 mt-3 mb-1 hidden text-[11px] tracking-wider text-muted uppercase md:block">{{ group.label }}</div>
                    <component
                        :is="item.external ? 'a' : Link"
                        v-for="item in group.items"
                        :key="item.href"
                        :href="item.href"
                        class="flex items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-sm"
                        :class="isActive(item.href) ? 'bg-brand text-white' : 'text-ink hover:bg-brand-soft'"
                        :aria-current="isActive(item.href) ? 'page' : undefined"
                    >
                        {{ item.label }}
                        <span
                            v-if="item.count && counts[item.count]"
                            class="rounded-full bg-danger-soft px-1.5 text-[11px] font-bold text-danger"
                        >{{ counts[item.count] }}</span>
                    </component>
                </div>
            </nav>
            <main class="min-w-0 px-4 py-5 sm:px-6">
                <h1 class="text-xl font-semibold">{{ props.title }}</h1>
                <p v-if="props.subtitle" class="mt-0.5 text-sm text-muted">{{ props.subtitle }}</p>
                <FlashBanner class="mt-3" />
                <div class="mt-4">
                    <slot />
                </div>
            </main>
        </div>
    </div>
</template>
