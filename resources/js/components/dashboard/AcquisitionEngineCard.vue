<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, FlaskConical, Target, TrendingUp } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

export type AcquisitionFunnel = {
    headline: string;
    period: string;
    stages: Array<{
        key: string;
        label: string;
        count: number;
        rate_from_previous: number | null;
        href: string | null;
    }>;
    summary: {
        targeted: number;
        contacted: number;
        responses: number;
        conversations: number;
        qualified: number;
        demos: number;
        customers: number;
        response_rate: number;
        qualified_per_100_targeted: number;
    };
};

export type AcquisitionExperiment = {
    active: boolean;
    niche: string;
    target_prospects: number;
    progress_pct: number;
    message_angle?: string | null;
    started_at?: string;
} | null;

const props = defineProps<{
    funnel: AcquisitionFunnel;
    experiment: AcquisitionExperiment;
    canDiscover?: boolean;
}>();

const hasActivity = computed(() => props.funnel.stages.some((s) => s.count > 0));

const highlight = computed(() => {
    const s = props.funnel.summary;
    if (s.customers > 0) return `${s.customers} customer${s.customers === 1 ? '' : 's'} won`;
    if (s.demos > 0) return `${s.demos} demo${s.demos === 1 ? '' : 's'} booked`;
    if (s.responses > 0) return `${s.response_rate}% response rate`;
    if (s.contacted > 0) return `${s.contacted} contacted`;
    return 'Launch outreach to fill your funnel';
});

const headlineStats = computed(() => [
    { label: 'Response rate', value: `${props.funnel.summary.response_rate}%` },
    { label: 'Qualified per 100', value: String(props.funnel.summary.qualified_per_100_targeted) },
    { label: 'Demos booked', value: props.funnel.summary.demos.toLocaleString() },
]);

const shortLabels: Record<string, string> = {
    targeted: 'Targeted',
    contacted: 'Contacted',
    responses: 'Replies',
    conversations: 'Conversations',
    qualified: 'Qualified',
    demos: 'Demos',
    customers: 'Won',
};

const rows = computed(() => {
    const max = Math.max(1, ...props.funnel.stages.map((s) => s.count));

    return props.funnel.stages.map((s) => ({
        ...s,
        short: shortLabels[s.key] ?? s.label,
        // A small but real count still has to be visible.
        width: s.count > 0 ? Math.max(3, (s.count / max) * 100) : 0,
    }));
});

const experimentProgress = computed(() => Math.min(100, Math.max(0, props.experiment?.progress_pct ?? 0)));
</script>

<template>
    <section class="relative flex h-full min-w-0 flex-col overflow-hidden rounded-3xl border border-border/60 bg-card p-4 shadow-sm sm:p-6">
        <div class="pointer-events-none absolute -top-24 -right-16 size-56 rounded-full bg-emerald-400/15 blur-3xl dark:bg-emerald-500/10" />

        <header class="relative flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-emerald-400 to-teal-600 text-white shadow-md ring-4 shadow-emerald-600/20 ring-emerald-500/10">
                    <TrendingUp class="size-5" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-base font-semibold text-foreground">{{ funnel.headline }}</h2>
                    <p class="truncate text-xs text-muted-foreground">{{ highlight }}</p>
                </div>
            </div>
            <Link
                href="/ai-employee"
                class="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full bg-emerald-700 px-3.5 text-xs font-semibold text-white shadow-sm transition hover:bg-emerald-800"
            >
                <Target class="size-3.5" />
                Grow pipeline
            </Link>
        </header>

        <div v-if="!hasActivity" class="relative mt-5 flex flex-1 flex-col items-center justify-center gap-3 rounded-2xl border border-dashed border-border/70 bg-muted/20 p-6 text-center">
            <p class="max-w-sm text-sm text-muted-foreground">
                <template v-if="canDiscover === false">
                    Connect a search platform (LinkedIn, Instagram, …) in Integrations before finding people, then Launch your first experiment.
                </template>
                <template v-else>
                    Target → contact → reply → qualify → demo → win. Your first experiment is in Command Center — Launch when ready.
                </template>
            </p>
            <Link :href="canDiscover === false ? '/integrations' : '/ai-employee'">
                <Button size="sm" variant="outline" class="h-8 rounded-full px-3 text-xs">
                    {{ canDiscover === false ? 'Connect a platform' : 'Open Command Center' }}
                    <ArrowRight class="ml-1 size-3" />
                </Button>
            </Link>
        </div>

        <template v-else>
            <dl class="relative mt-5 grid grid-cols-3 divide-x divide-border/60 rounded-2xl border border-border/60 bg-muted/30">
                <div v-for="stat in headlineStats" :key="stat.label" class="flex min-w-0 flex-col-reverse px-3 py-3 sm:px-4">
                    <dt class="mt-0.5 text-[11px] leading-tight text-muted-foreground">{{ stat.label }}</dt>
                    <dd class="text-xl font-semibold tracking-tight text-foreground sm:text-2xl">{{ stat.value }}</dd>
                </div>
            </dl>

            <div class="relative mt-5 flex-1">
                <div class="mb-1 flex items-center gap-3 px-2 text-[10px] font-semibold tracking-wider text-muted-foreground uppercase">
                    <span class="w-24 shrink-0">Stage</span>
                    <span class="flex-1" />
                    <span class="w-10 shrink-0 text-right">Count</span>
                    <span class="w-12 shrink-0 text-right">Rate</span>
                </div>
                <ol>
                    <li v-for="row in rows" :key="row.key">
                        <component
                            :is="row.href ? Link : 'div'"
                            :href="row.href ?? undefined"
                            :title="`${row.label}: ${row.count.toLocaleString()}`"
                            class="group flex items-center gap-3 rounded-lg px-2 py-1.5 transition hover:bg-muted/50"
                        >
                            <span class="w-24 shrink-0 truncate text-xs text-muted-foreground group-hover:text-foreground">{{ row.short }}</span>
                            <span class="h-3 min-w-0 flex-1 overflow-hidden rounded-r bg-muted/60">
                                <span
                                    class="block h-full rounded-r bg-emerald-600 transition-[width,filter] duration-700 group-hover:brightness-110 dark:bg-emerald-500"
                                    :style="{ width: `${row.width}%` }"
                                />
                            </span>
                            <span class="w-10 shrink-0 text-right text-sm font-semibold tabular-nums" :class="row.count > 0 ? 'text-foreground' : 'text-muted-foreground'">
                                {{ row.count.toLocaleString() }}
                            </span>
                            <span class="w-12 shrink-0 text-right text-[11px] tabular-nums text-muted-foreground">
                                {{ row.rate_from_previous === null ? '' : `${row.rate_from_previous}%` }}
                            </span>
                        </component>
                    </li>
                </ol>
            </div>
        </template>

        <div v-if="experiment?.active" class="relative mt-4 rounded-2xl border border-amber-500/25 bg-amber-50/70 p-3 dark:bg-amber-950/20">
            <div class="flex items-center justify-between gap-3 text-xs">
                <p class="flex min-w-0 items-center gap-1.5 text-amber-950 dark:text-amber-100" :title="experiment.niche">
                    <FlaskConical class="size-3.5 shrink-0" />
                    <span class="shrink-0 font-semibold">Experiment</span>
                    <span class="truncate">{{ experiment.niche }}</span>
                </p>
                <span class="shrink-0 font-medium tabular-nums text-amber-900 dark:text-amber-200">
                    {{ experiment.progress_pct }}% of {{ experiment.target_prospects.toLocaleString() }}
                </span>
            </div>
            <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-amber-500/20">
                <div class="h-full rounded-full bg-amber-500" :style="{ width: `${experimentProgress}%` }" />
            </div>
        </div>
    </section>
</template>
