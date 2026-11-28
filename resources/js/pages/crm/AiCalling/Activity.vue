<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import PageLinks from '@/components/ai-calling/PageLinks.vue';
import { Button } from '@/components/ui/button';
import EmptyState from '@/components/ui/EmptyState.vue';
import {
    CircleAlert,
    CircleCheck,
    Info,
    ScrollText,
    TriangleAlert,
} from '@lucide/vue';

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
    logs: {
        data: Log[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    severity: string | null;
    attention: number;
}>();

const filters = [
    { value: null, label: 'Everything' },
    { value: 'error', label: 'Errors' },
    { value: 'warning', label: 'Warnings' },
    { value: 'info', label: 'Info' },
];
const styles = {
    info: {
        icon: Info,
        tone: 'bg-blue-500/10 text-blue-600 dark:text-blue-300',
        name: 'Info',
    },
    warning: {
        icon: TriangleAlert,
        tone: 'bg-amber-500/10 text-amber-600 dark:text-amber-300',
        name: 'Warning',
    },
    error: {
        icon: CircleAlert,
        tone: 'bg-rose-500/10 text-rose-600 dark:text-rose-300',
        name: 'Error',
    },
};

const dayName = (iso: string) => {
    const date = new Date(iso);
    const yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);

    if (date.toDateString() === new Date().toDateString()) {
        return 'Today';
    }

    if (date.toDateString() === yesterday.toDateString()) {
        return 'Yesterday';
    }

    return date.toLocaleDateString(undefined, {
        weekday: 'long',
        month: 'short',
        day: 'numeric',
    });
};
const time = (iso: string) =>
    new Date(iso).toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });

/** Entries arrive newest first, so entries from one day are already next to each other. */
const days = computed(() => {
    const out: { name: string; entries: Log[] }[] = [];

    for (const log of props.logs.data) {
        const name = dayName(log.at);

        if (out[out.length - 1]?.name !== name) {
            out.push({ name, entries: [] });
        }

        out[out.length - 1].entries.push(log);
    }

    return out;
});

function detail(meta: Record<string, unknown> | null) {
    if (!meta) {
        return '';
    }

    return Object.entries(meta)
        .filter(([, v]) => v !== null && v !== '' && v !== undefined)
        .map(([k, v]) => `${k.replace(/_/g, ' ')}: ${v}`)
        .join(' · ');
}
</script>

<template>
    <Head title="AI Calling Activity" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold">
            <ScrollText class="size-6" /> Activity Log
        </h1>
        <AiCallingTabs />

        <div
            class="mb-4 flex flex-wrap items-center gap-3 rounded-2xl border p-4"
            :class="
                attention > 0
                    ? 'border-rose-500/30 bg-rose-500/10'
                    : 'border-emerald-500/30 bg-emerald-500/10'
            "
        >
            <component
                :is="attention > 0 ? CircleAlert : CircleCheck"
                class="size-6 shrink-0"
                :class="
                    attention > 0
                        ? 'text-rose-600 dark:text-rose-300'
                        : 'text-emerald-600 dark:text-emerald-300'
                "
            />
            <div class="min-w-0 flex-1">
                <div class="font-semibold">
                    {{
                        attention > 0
                            ? `${attention} ${attention === 1 ? 'error needs' : 'errors need'} a look`
                            : 'All clear'
                    }}
                </div>
                <div class="text-sm text-muted-foreground">
                    {{
                        attention > 0
                            ? 'From the last 7 days.'
                            : 'No errors in the last 7 days.'
                    }}
                </div>
            </div>
            <Button
                v-if="attention > 0 && severity !== 'error'"
                as-child
                size="sm"
            >
                <Link href="/ai-calling/activity?severity=error"
                    >Show errors</Link
                >
            </Button>
        </div>

        <nav aria-label="Filter activity" class="mb-5 flex flex-wrap gap-2">
            <Link
                v-for="f in filters"
                :key="f.label"
                :href="
                    f.value
                        ? `/ai-calling/activity?severity=${f.value}`
                        : '/ai-calling/activity'
                "
                preserve-state
                :aria-current="severity === f.value ? 'true' : undefined"
                class="rounded-full border px-3.5 py-1.5 text-sm font-medium transition"
                :class="
                    severity === f.value
                        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                        : 'bg-card text-foreground/70 hover:border-primary/40 hover:text-foreground'
                "
            >
                {{ f.label }}
            </Link>
        </nav>

        <EmptyState
            v-if="!logs.data.length"
            :icon="ScrollText"
            :title="severity ? 'Nothing here' : 'Nothing recorded yet'"
            :description="
                severity
                    ? 'No entries of this kind.'
                    : 'Every call, setting change and compliance check will show up here as it happens.'
            "
        />

        <section v-for="d in days" :key="d.name" class="mb-5">
            <h2 class="mb-2 text-sm font-semibold text-muted-foreground">
                {{ d.name }}
            </h2>
            <ol class="rounded-2xl border bg-card p-4 shadow-sm">
                <li
                    v-for="(l, i) in d.entries"
                    :key="l.id"
                    class="relative flex gap-3 pb-5 last:pb-0"
                    :title="l.action.replace(/_/g, ' ')"
                >
                    <span
                        v-if="i < d.entries.length - 1"
                        class="absolute top-10 bottom-1 left-[1.1rem] w-px bg-border"
                        aria-hidden="true"
                    />
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-full"
                        :class="styles[l.severity].tone"
                    >
                        <component
                            :is="styles[l.severity].icon"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <span class="sr-only">{{
                            styles[l.severity].name
                        }}</span>
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-medium break-words">
                            {{ l.summary }}
                        </div>
                        <div
                            v-if="detail(l.meta)"
                            class="truncate text-xs text-muted-foreground"
                            :title="detail(l.meta)"
                        >
                            {{ detail(l.meta) }}
                        </div>
                        <div class="mt-0.5 text-xs text-muted-foreground">
                            {{ l.actor }} · {{ time(l.at) }}
                        </div>
                    </div>
                </li>
            </ol>
        </section>

        <PageLinks :links="logs.links" />
    </div>
</template>
