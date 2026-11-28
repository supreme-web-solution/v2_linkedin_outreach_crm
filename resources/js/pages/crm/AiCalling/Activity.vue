<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ScrollText } from '@lucide/vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Activity Log', href: '/ai-calling/activity' },
        ],
    },
});

interface Log {
    id: number;
    at: string;
    actor: string;
    action: string;
    severity: 'info' | 'warning' | 'error';
    summary: string;
    meta: Record<string, unknown> | null;
}

const props = defineProps<{
    logs: { data: Log[]; links: { url: string | null; label: string; active: boolean }[] };
    severity: string | null;
    attention: number;
}>();

const dot: Record<string, string> = { info: 'bg-blue-500', warning: 'bg-amber-500', error: 'bg-red-500' };
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' });

function filter(e: Event) {
    const v = (e.target as HTMLSelectElement).value;
    router.get('/ai-calling/activity', v ? { severity: v } : {}, { preserveState: true });
}
function detail(meta: Record<string, unknown> | null) {
    if (!meta) return '';
    return Object.entries(meta)
        .filter(([, v]) => v !== null && v !== '' && v !== undefined)
        .map(([k, v]) => `${k.replace(/_/g, ' ')}: ${v}`)
        .join(' · ');
}
</script>

<template>
    <Head title="AI Calling Activity" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><ScrollText class="size-6" /> Activity Log</h1>
            <AppSelect :value="props.severity ?? ''" class="h-9 rounded-md border bg-background px-3 text-sm" @change="filter">
                <option value="">Everything</option>
                <option value="error">Errors only</option>
                <option value="warning">Warnings only</option>
                <option value="info">Info only</option>
            </AppSelect>
        </div>
        <AiCallingTabs />

        <div v-if="attention > 0" class="mb-4 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
            {{ attention }} error{{ attention === 1 ? '' : 's' }} in the last 7 days need a look. Use the filter above to see them.
        </div>

        <p class="mb-3 text-xs text-muted-foreground">
            A permanent record of who changed what, and what the system did: calls placed, failures, compliance stops, opt-outs and settings changes.
        </p>

        <EmptyState v-if="!logs.data.length" :icon="ScrollText" title="Nothing recorded yet" description="Every call, setting change and compliance check will show up here as it happens." />

        <ul class="divide-y rounded-lg border bg-card">
            <li v-for="l in logs.data" :key="l.id" class="flex gap-3 p-3">
                <span class="mt-1.5 size-2.5 shrink-0 rounded-full" :class="dot[l.severity]" />
                <div class="min-w-0 flex-1">
                    <div class="text-sm">{{ l.summary }}</div>
                    <div v-if="detail(l.meta)" class="truncate text-xs text-muted-foreground">{{ detail(l.meta) }}</div>
                    <div class="mt-0.5 text-xs text-muted-foreground">{{ l.actor }} · {{ l.action }} · {{ when(l.at) }}</div>
                </div>
            </li>
        </ul>

        <div v-if="logs.links.length > 3" class="mt-4 flex flex-wrap gap-1">
            <template v-for="l in logs.links" :key="l.label">
                <Link v-if="l.url" :href="l.url" class="rounded border px-3 py-1 text-xs" :class="l.active ? 'bg-primary text-primary-foreground' : ''" v-html="l.label" />
            </template>
        </div>
    </div>
</template>
