<script setup lang="ts">
import { Button } from '@/components/ui/button';
import FlashBanner from '@/components/ui/FlashBanner.vue';
import { Head, router } from '@inertiajs/vue3';
import { CheckCircle2, ChevronDown, TriangleAlert } from '@lucide/vue';
import { computed, ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Provider health', href: '/admin/provider-health' },
        ],
    },
});

interface Provider {
    service: string;
    purpose: string;
    problem: boolean;
    problems: string[];
    last_problem_at: string | null;
}

interface Incident {
    id: number;
    service: string;
    kind: string;
    kind_label: string;
    message: string;
    http_status: number | null;
    endpoint: string | null;
    reference: string | null;
    account_id: string | null;
    occurrences: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
    resolved_at: string | null;
}

const props = defineProps<{ providers: Provider[]; open: Incident[]; recent: Incident[] }>();

const expanded = ref<number | null>(null);
const toggle = (id: number) => (expanded.value = expanded.value === id ? null : id);
const hasProblems = computed(() => props.open.length > 0);

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';

function markFixed(incident: Incident) {
    if (!confirm(`Mark the ${incident.service} problem as fixed? It comes back if the service fails again.`)) return;
    router.post(`/admin/provider-health/${incident.id}/resolve`, {}, { preserveScroll: true });
}

function markAllFixed() {
    if (!confirm('Mark every open problem as fixed? They come back if a service fails again.')) return;
    router.post('/admin/provider-health/resolve-all', {}, { preserveScroll: true });
}

function clearHistory() {
    if (!confirm('Delete the list of fixed problems? This cannot be undone.')) return;
    router.delete('/admin/provider-health/history', { preserveScroll: true });
}

function facts(row: Incident): [string, string | number | null][] {
    return (
        [
            ['Request', row.endpoint],
            ['Connected account', row.account_id],
            ['Reference', row.reference],
            ['First seen', when(row.first_seen_at)],
        ] as [string, string | number | null][]
    ).filter(([, value]) => value !== null && value !== '');
}
</script>

<template>
    <Head title="Provider health" />

    <div class="flex h-full flex-1 flex-col gap-5 p-4 md:p-6">
        <FlashBanner />

        <div>
            <h1 class="text-xl font-semibold tracking-tight">Provider health</h1>
            <p class="mt-1 text-sm text-muted-foreground">
                Platform admins only. Shows when a service we pay for stops working for everyone: out of credits, payment
                needed, key rejected, rate limited for a long time, or not reachable. A problem closes itself when the
                service works again.
            </p>
        </div>

        <div
            class="flex items-start gap-3 rounded-xl border p-4 text-sm"
            :class="
                hasProblems
                    ? 'border-red-200 bg-red-50 text-red-900 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-200'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-200'
            "
        >
            <TriangleAlert v-if="hasProblems" class="mt-0.5 size-5 shrink-0" />
            <CheckCircle2 v-else class="mt-0.5 size-5 shrink-0" />
            <div>
                <p class="font-medium">
                    {{ hasProblems ? `${open.length} open problem${open.length === 1 ? '' : 's'}` : 'No problems reported' }}
                </p>
                <p class="mt-0.5 opacity-90">
                    {{
                        hasProblems
                            ? 'Fix these first. Customers see failures or empty results until they are fixed.'
                            : 'Every service is answering normally as far as we can tell.'
                    }}
                </p>
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <div v-for="p in providers" :key="p.service" class="rounded-xl border border-border bg-card p-4 shadow-sm">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ p.service }}</span>
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium"
                        :class="
                            p.problem
                                ? 'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300'
                                : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300'
                        "
                    >
                        <span class="size-1.5 rounded-full" :class="p.problem ? 'bg-red-500' : 'bg-emerald-500'" />
                        {{ p.problem ? 'Problem' : 'OK' }}
                    </span>
                </div>
                <p class="mt-1 text-xs text-muted-foreground">{{ p.purpose }}</p>
                <p v-if="p.problem" class="mt-2 text-xs text-red-600 dark:text-red-400">{{ p.problems.join(', ') }}</p>
                <p v-else-if="p.last_problem_at" class="mt-2 text-xs text-muted-foreground">Last problem {{ when(p.last_problem_at) }}</p>
            </div>
        </div>

        <section v-if="open.length">
            <div class="mb-2 flex items-center justify-between gap-3">
                <h2 class="text-sm font-semibold">Open problems</h2>
                <Button type="button" variant="outline" size="sm" @click="markAllFixed">Clear all</Button>
            </div>
            <ul class="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <li v-for="row in open" :key="row.id">
                    <div class="flex items-start gap-3 px-4 py-3 text-sm">
                        <button type="button" class="flex min-w-0 flex-1 items-start gap-3 text-left" :aria-expanded="expanded === row.id" @click="toggle(row.id)">
                            <ChevronDown class="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform" :class="expanded === row.id ? '' : '-rotate-90'" />
                            <span class="grid min-w-0 flex-1 gap-x-4 gap-y-1 md:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)_auto]">
                                <span class="min-w-0">
                                    <span class="block font-medium">{{ row.service }}</span>
                                    <span class="block text-xs text-red-600 dark:text-red-400">
                                        {{ row.kind_label }}<template v-if="row.http_status"> · HTTP {{ row.http_status }}</template>
                                    </span>
                                </span>
                                <span class="line-clamp-2 min-w-0 break-words">{{ row.message }}</span>
                                <span class="text-xs text-muted-foreground md:text-right">
                                    <span class="block whitespace-nowrap">Last {{ when(row.last_seen_at) }}</span>
                                    <span class="block">{{ row.occurrences }} time{{ row.occurrences === 1 ? '' : 's' }}</span>
                                </span>
                            </span>
                        </button>
                        <Button type="button" variant="outline" size="sm" @click="markFixed(row)">Mark fixed</Button>
                    </div>
                    <div v-if="expanded === row.id" class="border-t border-border bg-muted/20 px-4 py-3 pl-11 text-xs">
                        <p class="mb-3 whitespace-pre-wrap break-words">{{ row.message }}</p>
                        <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                            <div v-for="[label, value] in facts(row)" :key="label">
                                <dt class="text-muted-foreground">{{ label }}</dt>
                                <dd class="break-all font-mono">{{ value }}</dd>
                            </div>
                        </dl>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="recent.length">
            <div class="mb-2 flex items-center justify-between gap-3">
                <h2 class="text-sm font-semibold">Fixed in the last 14 days</h2>
                <Button type="button" variant="outline" size="sm" @click="clearHistory">Clear history</Button>
            </div>
            <ul class="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <li v-for="row in recent" :key="row.id" class="grid gap-x-4 gap-y-1 px-4 py-3 text-sm md:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)_auto]">
                    <span class="min-w-0">
                        <span class="block font-medium">{{ row.service }}</span>
                        <span class="block text-xs text-muted-foreground">{{ row.kind_label }}</span>
                    </span>
                    <span class="line-clamp-2 min-w-0 break-words text-muted-foreground">{{ row.message }}</span>
                    <span class="text-xs text-muted-foreground md:text-right">
                        <span class="block whitespace-nowrap">Fixed {{ when(row.resolved_at) }}</span>
                        <span class="block">{{ row.occurrences }} time{{ row.occurrences === 1 ? '' : 's' }}</span>
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>
