<script setup lang="ts">
import AppToolbarButton from '@/components/crm/AppToolbarButton.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import EmptyState from '@/components/ui/EmptyState.vue';
import FlashBanner from '@/components/ui/FlashBanner.vue';
import { Head, router } from '@inertiajs/vue3';
import { ChevronDown, Search, ShieldCheck, Trash2 } from '@lucide/vue';
import { ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Error log', href: '/admin/error-log' },
        ],
    },
});

interface ErrorRow {
    id: number;
    source: string;
    user: { id: number; name: string; email: string } | null;
    organization_id: number | null;
    activity: string;
    page: string | null;
    channel: string | null;
    channel_label: string | null;
    account_id: string | null;
    status: number | null;
    error_type: string | null;
    title: string;
    detail: string | null;
    endpoint: string | null;
    reference: string | null;
    occurrences: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
}

const props = defineProps<{
    logs: {
        data: ErrorRow[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    sources: string[];
    filters: { q: string; source: string };
    keepDays: number;
}>();

const search = ref(props.filters.q);
const source = ref(props.filters.source);
const expandedId = ref<number | null>(null);

function runSearch() {
    router.get(
        '/admin/error-log',
        { q: search.value || undefined, source: source.value || undefined },
        { preserveState: true, replace: true },
    );
}

function clearLog() {
    if (!confirm('Delete every entry in the error log? This cannot be undone.')) return;
    router.delete('/admin/error-log', {
        onSuccess: () => {
            search.value = '';
            source.value = '';
            expandedId.value = null;
        },
    });
}

function toggle(id: number) {
    expandedId.value = expandedId.value === id ? null : id;
}

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';

function facts(row: ErrorRow): [string, string | number | null][] {
    const all: [string, string | number | null][] = [
        ['Error type', row.error_type],
        ['Request', row.endpoint],
        ['Page', row.page],
        ['Connected account', row.account_id],
        ['Reference', row.reference],
        ['User ID', row.user?.id ?? null],
        ['Organization ID', row.organization_id],
        ['First seen', row.occurrences > 1 ? when(row.first_seen_at) : null],
    ];

    return all.filter(([, value]) => value !== null && value !== '');
}
</script>

<template>
    <Head title="Error log" />

    <div class="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
        <FlashBanner />
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold tracking-tight">Error log</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Platform admins only. Failed calls to outside services and errors in the app: who hit them and what they
                    were doing. Kept for {{ keepDays }} days.
                </p>
            </div>
            <div class="flex items-center gap-3">
                <span class="text-sm text-muted-foreground">{{ logs.total }} total</span>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="text-red-600 dark:text-red-400"
                    :disabled="!sources.length"
                    @click="clearLog"
                >
                    <Trash2 class="size-4" />
                    Clear log
                </Button>
            </div>
        </div>

        <form class="flex flex-wrap items-end gap-2" @submit.prevent="runSearch">
            <label class="flex min-w-[200px] flex-1 flex-col gap-1 text-xs">
                <span class="text-muted-foreground">Search</span>
                <input
                    v-model="search"
                    type="search"
                    class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                    placeholder="Name, email, action, channel or error"
                />
            </label>
            <div class="flex flex-col gap-1 text-xs">
                <span class="text-muted-foreground">Source</span>
                <AppSelect v-model="source" class="h-9 min-w-[10rem] text-sm">
                    <option value="">All sources</option>
                    <option v-for="s in sources" :key="s" :value="s">{{ s }}</option>
                </AppSelect>
            </div>
            <AppToolbarButton type="submit" class="h-9">
                <Search class="size-4" />
                Filter
            </AppToolbarButton>
        </form>

        <EmptyState
            v-if="!logs.data.length"
            :icon="ShieldCheck"
            :title="filters.q || filters.source ? 'No errors match these filters' : 'No errors recorded'"
            :description="
                filters.q || filters.source
                    ? 'Try a different search or source.'
                    : 'New errors appear here as they happen.'
            "
        />

        <ul v-else class="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card shadow-sm">
            <li v-for="row in logs.data" :key="row.id">
                <button
                    type="button"
                    class="flex w-full items-start gap-3 px-4 py-3 text-left text-sm hover:bg-muted/30"
                    :aria-expanded="expandedId === row.id"
                    @click="toggle(row.id)"
                >
                    <ChevronDown class="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform" :class="expandedId === row.id ? '' : '-rotate-90'" />
                    <span class="grid min-w-0 flex-1 gap-x-4 gap-y-1 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.4fr)_auto]">
                        <span class="min-w-0">
                            <span class="block truncate font-medium">{{ row.user?.name ?? 'Unknown user' }}</span>
                            <span class="block truncate text-xs text-muted-foreground">{{ row.user?.email }}</span>
                        </span>
                        <span class="min-w-0">
                            <span class="block break-words">{{ row.activity }}</span>
                            <span v-if="row.channel_label" class="block text-xs text-muted-foreground">{{ row.channel_label }}</span>
                        </span>
                        <span class="min-w-0">
                            <span class="line-clamp-2 break-words">{{ row.title }}</span>
                            <span class="block text-xs text-red-600 dark:text-red-400">
                                {{ row.source }}<template v-if="row.status"> · HTTP {{ row.status }}</template>
                            </span>
                        </span>
                        <span class="text-xs text-muted-foreground md:text-right">
                            <span class="block whitespace-nowrap">{{ when(row.last_seen_at) }}</span>
                            <span v-if="row.occurrences > 1" class="block">{{ row.occurrences }} times</span>
                        </span>
                    </span>
                </button>
                <div v-if="expandedId === row.id" class="border-t border-border bg-muted/20 px-4 py-3 pl-11 text-xs">
                    <p v-if="row.detail" class="mb-3 whitespace-pre-wrap break-words">{{ row.detail }}</p>
                    <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                        <div v-for="[label, value] in facts(row)" :key="label">
                            <dt class="text-muted-foreground">{{ label }}</dt>
                            <dd class="break-all font-mono">{{ value }}</dd>
                        </div>
                    </dl>
                </div>
            </li>
        </ul>

        <div v-if="logs.last_page > 1" class="flex items-center justify-between text-sm">
            <span class="text-muted-foreground">Page {{ logs.current_page }} / {{ logs.last_page }}</span>
            <div class="flex gap-2">
                <AppToolbarButton
                    v-if="logs.prev_page_url"
                    type="button"
                    @click="router.get(logs.prev_page_url!, {}, { preserveState: true })"
                >
                    Previous
                </AppToolbarButton>
                <AppToolbarButton
                    v-if="logs.next_page_url"
                    type="button"
                    @click="router.get(logs.next_page_url!, {}, { preserveState: true })"
                >
                    Next
                </AppToolbarButton>
            </div>
        </div>
    </div>
</template>
