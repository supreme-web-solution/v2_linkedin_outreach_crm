<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { History as HistoryIcon } from '@lucide/vue';
import { ref } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Call History', href: '/ai-calling/history' },
        ],
    },
});

interface Row {
    id: number;
    contact: string;
    company: string | null;
    agent: string | null;
    agent_version: number | null;
    campaign: string | null;
    status: string;
    outcome: string | null;
    duration_seconds: number | null;
    interest_score: number | null;
    summary: string | null;
    next_action: string | null;
    main_problem: string | null;
    objections: string | null;
    transcript: string | null;
    created_at: string;
}

const props = defineProps<{
    sessions: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] };
    outcome: string | null;
}>();

const open = ref<number | null>(null);
const outcomes = ['interested', 'appointment_booked', 'appointment_requested', 'callback', 'not_interested', 'voicemail', 'no_answer', 'opted_out', 'wrong_number', 'failed'];

function filter(e: Event) {
    const v = (e.target as HTMLSelectElement).value;
    router.get('/ai-calling/history', v ? { outcome: v } : {}, { preserveState: true });
}
const label = (o: string | null) => (o ? o.replace(/_/g, ' ') : 'in progress');
const dur = (s: number | null) => (s ? `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` : '-');
const tone = (o: string | null) =>
    ['interested', 'appointment_booked', 'appointment_requested'].includes(o ?? '') ? 'bg-green-100 text-green-700' : ['opted_out', 'wrong_number', 'failed'].includes(o ?? '') ? 'bg-red-100 text-red-700' : 'bg-muted text-muted-foreground';
</script>

<template>
    <Head title="AI Call History" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex items-center justify-between">
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><HistoryIcon class="size-6" /> Call History</h1>
            <AppSelect :value="props.outcome ?? ''" class="h-9 rounded-md border bg-background px-3 text-sm" @change="filter">
                <option value="">All outcomes</option>
                <option v-for="o in outcomes" :key="o" :value="o">{{ label(o) }}</option>
            </AppSelect>
        </div>
        <AiCallingTabs />

        <EmptyState v-if="!sessions.data.length" :icon="HistoryIcon" title="No calls yet" description="Once your campaign starts calling, every call, summary and outcome is listed here." />

        <div class="space-y-2">
            <div v-for="s in sessions.data" :key="s.id" class="rounded-lg border bg-card">
                <button class="flex w-full flex-wrap items-center gap-3 p-3 text-left" @click="open = open === s.id ? null : s.id">
                    <div class="min-w-40 flex-1">
                        <div class="text-sm font-medium">{{ s.contact }}</div>
                        <div class="text-xs text-muted-foreground">{{ s.company }} · {{ s.campaign }} · {{ s.agent }} v{{ s.agent_version }}</div>
                    </div>
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="tone(s.outcome)">{{ label(s.outcome) }}</span>
                    <span class="w-14 text-right text-xs text-muted-foreground">{{ dur(s.duration_seconds) }}</span>
                    <span v-if="s.interest_score !== null" class="w-16 text-right text-xs">{{ s.interest_score }}/100</span>
                </button>
                <div v-if="open === s.id" class="space-y-3 border-t p-4 text-sm">
                    <div v-if="s.summary"><div class="text-xs font-medium text-muted-foreground">Summary</div>{{ s.summary }}</div>
                    <div class="grid gap-3 md:grid-cols-3">
                        <div v-if="s.main_problem"><div class="text-xs font-medium text-muted-foreground">Main problem</div>{{ s.main_problem }}</div>
                        <div v-if="s.objections"><div class="text-xs font-medium text-muted-foreground">Objections</div>{{ s.objections }}</div>
                        <div v-if="s.next_action"><div class="text-xs font-medium text-muted-foreground">Recommended next action</div>{{ s.next_action }}</div>
                    </div>
                    <div v-if="s.transcript">
                        <div class="text-xs font-medium text-muted-foreground">Transcript</div>
                        <pre class="mt-1 max-h-72 overflow-auto whitespace-pre-wrap rounded bg-muted p-3 text-xs">{{ s.transcript }}</pre>
                    </div>
                    <div v-if="!s.summary && !s.transcript" class="text-xs text-muted-foreground">Analysis will appear here shortly after the call ends.</div>
                </div>
            </div>
        </div>

        <div v-if="sessions.links.length > 3" class="mt-4 flex flex-wrap gap-1">
            <template v-for="l in sessions.links" :key="l.label">
                <Link v-if="l.url" :href="l.url" class="rounded border px-3 py-1 text-xs" :class="l.active ? 'bg-primary text-primary-foreground' : ''" v-html="l.label" />
            </template>
        </div>
    </div>
</template>
