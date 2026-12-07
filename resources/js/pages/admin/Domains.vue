<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Domains', href: '/admin/domains' }] },
});

type Status = 'live' | 'securing' | 'waiting' | 'off';

interface DomainRow {
    id: number;
    domain: string;
    brandName: string;
    account: { name: string; email: string } | null;
    status: Status;
    hostnameStatus: string | null;
    certificateStatus: string | null;
    message: string | null;
    checkedAt: string | null;
}

const props = defineProps<{
    configured: boolean;
    error: string | null;
    domains: DomainRow[];
    unlinked: { id: string; hostname: string; status: string | null; ssl_status: string | null }[];
}>();

const page = usePage();
const flashSuccess = computed(() => (page.props.flash as { success?: string })?.success);
const flashError = computed(() => (page.props.flash as { error?: string })?.error);

const statuses: Record<Status, { label: string; class: string }> = {
    live: { label: 'Live', class: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' },
    securing: { label: 'Setting up security', class: 'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-200' },
    waiting: { label: 'Waiting for records', class: 'bg-muted text-muted-foreground' },
    off: { label: 'White label off', class: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300' },
};

const filter = ref<'all' | Status>('all');
const search = ref('');
const busy = ref(false);

const count = (status: Status) => props.domains.filter((d) => d.status === status).length;

const rows = computed(() => {
    const term = search.value.trim().toLowerCase();

    return props.domains.filter(
        (d) =>
            (filter.value === 'all' || d.status === filter.value) &&
            (!term || [d.domain, d.brandName, d.account?.name, d.account?.email].join(' ').toLowerCase().includes(term)),
    );
});

const options = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };

function check(row: DomainRow) {
    router.post(`/admin/domains/${row.id}/check`, {}, options);
}

function disconnect(row: DomainRow) {
    if (!confirm(`Disconnect ${row.domain}? The app stops answering on it. Their branding is kept.`)) return;
    router.delete(`/admin/domains/${row.id}`, options);
}

function removeUnlinked(id: string, hostname: string) {
    if (!confirm(`Delete ${hostname}? No account here is using it.`)) return;
    router.delete(`/admin/domains/unlinked/${id}`, options);
}

const button =
    'rounded-lg border border-border px-2.5 py-1.5 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted disabled:opacity-60';
const dangerButton =
    'rounded-lg border border-red-200 px-2.5 py-1.5 text-xs font-medium text-red-600 transition-colors hover:bg-red-50 disabled:opacity-60 dark:border-red-900/40 dark:hover:bg-red-950/30';
</script>

<template>
    <Head title="Domains" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">Domains</h1>
            <p class="mt-1 max-w-2xl text-sm text-muted-foreground">
                Every white-label domain, how far it has got, and whose account it is.
            </p>
        </div>

        <p v-if="flashSuccess" class="rounded-xl border border-green-200 bg-green-50 px-4 py-2.5 text-sm text-green-800 dark:border-green-900/40 dark:bg-green-950/30 dark:text-green-300">
            {{ flashSuccess }}
        </p>
        <p v-if="flashError" class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800 dark:border-red-900/40 dark:bg-red-950/30 dark:text-red-300">
            {{ flashError }}
        </p>
        <p v-if="!configured" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:border-amber-900/40 dark:bg-amber-500/10 dark:text-amber-200">
            Custom domains are not set up on this server yet. See docs/white-label.md.
        </p>
        <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800 dark:border-red-900/40 dark:bg-red-950/30 dark:text-red-300">
            Could not read the hostname list from Cloudflare: {{ error }}
        </p>

        <div class="flex flex-wrap items-center gap-2">
            <button
                v-for="key in (['all', 'live', 'securing', 'waiting', 'off'] as const)"
                :key="key"
                type="button"
                class="rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                :class="filter === key ? 'border-primary bg-primary/10 text-primary' : 'border-border bg-card text-muted-foreground hover:bg-muted'"
                @click="filter = key"
            >
                {{ key === 'all' ? 'All' : statuses[key].label }} ({{ key === 'all' ? domains.length : count(key) }})
            </button>
            <input
                v-model="search"
                type="search"
                placeholder="Search domain or account…"
                class="ml-auto w-full max-w-xs rounded-xl border border-border bg-card px-3 py-2 text-sm"
            />
        </div>

        <p v-if="rows.length === 0" class="rounded-xl border border-border bg-card px-4 py-10 text-center text-sm text-muted-foreground">
            {{ domains.length === 0 ? 'No one has added a domain yet.' : 'No domains match.' }}
        </p>
        <div v-else class="overflow-x-auto rounded-xl border border-border bg-card shadow-sm">
            <table class="w-full min-w-[52rem] text-sm">
                <thead class="border-b border-border bg-muted/40 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">Domain</th>
                        <th class="px-4 py-3 font-medium">Account</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3 font-medium">Last checked</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <tr v-for="row in rows" :key="row.id" class="align-top">
                        <td class="px-4 py-3">
                            <a v-if="row.status === 'live'" :href="`https://${row.domain}`" target="_blank" rel="noopener" class="font-medium text-primary hover:underline">{{ row.domain }}</a>
                            <span v-else class="font-medium">{{ row.domain }}</span>
                            <p class="text-xs text-muted-foreground">{{ row.brandName }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <template v-if="row.account">
                                <p class="font-medium">{{ row.account.name }}</p>
                                <p class="text-xs text-muted-foreground">{{ row.account.email }}</p>
                            </template>
                            <span v-else class="text-muted-foreground">—</span>
                        </td>
                        <td class="px-4 py-3">
                            <span class="inline-block rounded-full px-2 py-0.5 text-xs font-medium" :class="statuses[row.status].class">
                                {{ statuses[row.status].label }}
                            </span>
                            <p v-if="row.hostnameStatus || row.certificateStatus" class="mt-1 text-xs text-muted-foreground">
                                Hostname {{ row.hostnameStatus ?? 'unknown' }} · certificate {{ row.certificateStatus ?? 'unknown' }}
                            </p>
                            <p v-if="row.message" class="mt-1 max-w-xs text-xs text-muted-foreground">{{ row.message }}</p>
                        </td>
                        <td class="px-4 py-3 text-xs text-muted-foreground">
                            {{ row.checkedAt ? new Date(row.checkedAt).toLocaleString() : '—' }}
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1.5">
                                <button type="button" :class="button" :disabled="busy" @click="check(row)">Check now</button>
                                <button type="button" :class="dangerButton" :disabled="busy" @click="disconnect(row)">Disconnect</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="unlinked.length" class="rounded-xl border border-border bg-card shadow-sm">
            <div class="border-b border-border px-4 py-3">
                <h2 class="text-sm font-semibold">Not linked to any account</h2>
                <p class="text-xs text-muted-foreground">Registered in Cloudflare, but no account here uses them.</p>
            </div>
            <ul class="divide-y divide-border">
                <li v-for="row in unlinked" :key="row.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                    <div>
                        <p class="font-medium">{{ row.hostname }}</p>
                        <p class="text-xs text-muted-foreground">Hostname {{ row.status ?? 'unknown' }} · certificate {{ row.ssl_status ?? 'unknown' }}</p>
                    </div>
                    <button type="button" :class="dangerButton" :disabled="busy" @click="removeUnlinked(row.id, row.hostname)">Delete</button>
                </li>
            </ul>
        </div>
    </div>
</template>
