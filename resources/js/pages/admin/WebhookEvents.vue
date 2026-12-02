<script setup lang="ts">
import AppToolbarButton from '@/components/crm/AppToolbarButton.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import { Head, router } from '@inertiajs/vue3';
import { ChevronDown, Inbox, Search } from '@lucide/vue';
import { ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Webhook events', href: '/admin/webhook-events' },
        ],
    },
});

interface EventRow {
    id: number;
    event_id: string;
    event_type: string;
    user: { id: number; name: string; email: string } | null;
    account_id: string | null;
    processed_at: string | null;
    received_at: string | null;
    payload: string;
}

const props = defineProps<{
    events: {
        data: EventRow[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    types: string[];
    filters: { q: string; type: string; state: string };
    keepDays: number;
}>();

const search = ref(props.filters.q);
const type = ref(props.filters.type);
const state = ref(props.filters.state);
const expandedId = ref<number | null>(null);

function runSearch() {
    router.get(
        '/admin/webhook-events',
        { q: search.value || undefined, type: type.value || undefined, state: state.value || undefined },
        { preserveState: true, replace: true },
    );
}

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '—';
</script>

<template>
    <Head title="Webhook events" />

    <div class="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold tracking-tight">Webhook events</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Platform admins only. Every event the messaging service sends us, newest first. They are kept for
                    {{ keepDays }} days and no longer fill the application log.
                </p>
            </div>
            <span class="text-sm text-muted-foreground">{{ events.total }} total</span>
        </div>

        <form class="flex flex-wrap items-end gap-2" @submit.prevent="runSearch">
            <label class="flex min-w-[200px] flex-1 flex-col gap-1 text-xs">
                <span class="text-muted-foreground">Search</span>
                <input
                    v-model="search"
                    type="search"
                    class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                    placeholder="Event id, account id, user or anything in the payload"
                />
            </label>
            <div class="flex flex-col gap-1 text-xs">
                <span class="text-muted-foreground">Type</span>
                <AppSelect v-model="type" class="h-9 min-w-[10rem] text-sm">
                    <option value="">All types</option>
                    <option v-for="t in types" :key="t" :value="t">{{ t }}</option>
                </AppSelect>
            </div>
            <div class="flex flex-col gap-1 text-xs">
                <span class="text-muted-foreground">State</span>
                <AppSelect v-model="state" class="h-9 min-w-[9rem] text-sm">
                    <option value="">Any</option>
                    <option value="processed">Processed</option>
                    <option value="pending">Not processed</option>
                </AppSelect>
            </div>
            <AppToolbarButton type="submit" class="h-9">
                <Search class="size-4" />
                Filter
            </AppToolbarButton>
        </form>

        <EmptyState v-if="!events.data.length" :icon="Inbox" title="No events" description="Events appear here as the messaging service sends them." />

        <ul v-else class="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card shadow-sm">
            <li v-for="row in events.data" :key="row.id">
                <button
                    type="button"
                    class="flex w-full items-start gap-3 px-4 py-3 text-left text-sm hover:bg-muted/30"
                    :aria-expanded="expandedId === row.id"
                    @click="expandedId = expandedId === row.id ? null : row.id"
                >
                    <ChevronDown class="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform" :class="expandedId === row.id ? '' : '-rotate-90'" />
                    <span class="grid min-w-0 flex-1 gap-x-4 gap-y-1 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto]">
                        <span class="min-w-0 font-medium">{{ row.event_type }}</span>
                        <span class="min-w-0">
                            <span class="block truncate">{{ row.user?.name ?? 'No user matched' }}</span>
                            <span class="block truncate text-xs text-muted-foreground">{{ row.user?.email }}</span>
                        </span>
                        <span class="min-w-0 truncate font-mono text-xs text-muted-foreground">{{ row.account_id ?? '—' }}</span>
                        <span class="text-xs md:text-right">
                            <span class="block whitespace-nowrap text-muted-foreground">{{ when(row.received_at) }}</span>
                            <span :class="row.processed_at ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400'">
                                {{ row.processed_at ? 'Processed' : 'Not processed' }}
                            </span>
                        </span>
                    </span>
                </button>
                <div v-if="expandedId === row.id" class="border-t border-border bg-muted/20 px-4 py-3 pl-11 text-xs">
                    <p class="mb-2 break-all font-mono text-muted-foreground">{{ row.event_id }}</p>
                    <pre class="max-h-96 overflow-auto whitespace-pre-wrap break-all rounded-md bg-background p-3 font-mono">{{ row.payload }}</pre>
                </div>
            </li>
        </ul>

        <div v-if="events.last_page > 1" class="flex items-center justify-between text-sm">
            <span class="text-muted-foreground">Page {{ events.current_page }} / {{ events.last_page }}</span>
            <div class="flex gap-2">
                <AppToolbarButton v-if="events.prev_page_url" type="button" @click="router.get(events.prev_page_url!, {}, { preserveState: true })">Previous</AppToolbarButton>
                <AppToolbarButton v-if="events.next_page_url" type="button" @click="router.get(events.next_page_url!, {}, { preserveState: true })">Next</AppToolbarButton>
            </div>
        </div>
    </div>
</template>
