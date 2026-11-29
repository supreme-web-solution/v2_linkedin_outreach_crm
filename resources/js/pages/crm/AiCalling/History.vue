<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import HeroPanel from '@/components/ai-calling/HeroPanel.vue';
import InterestMeter from '@/components/ai-calling/InterestMeter.vue';
import PageLinks from '@/components/ai-calling/PageLinks.vue';
import RecordingPlayer from '@/components/ai-calling/RecordingPlayer.vue';
import StatusPill from '@/components/ai-calling/StatusPill.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/jsonRequest';
import { voiceAvatar } from '@/lib/voiceAgents';
import {
    ChevronDown,
    Clock,
    Headphones,
    History as HistoryIcon,
    ListChecks,
    MessageCircleQuestion,
    ShieldQuestion,
} from '@lucide/vue';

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
    is_test: boolean;
    contact: string;
    company: string | null;
    agent: string | null;
    agent_template?: string | null;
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
    has_transcript: boolean;
    has_recording: boolean;
    created_at: string;
}

const props = defineProps<{
    sessions: {
        data: Row[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    outcome: string | null;
}>();

const open = ref<number | null>(null);

/** Transcripts are long, so each is fetched the first time its call is opened. */
const transcripts = ref<Record<number, string>>({});
const failed = ref<Record<number, string>>({});

async function loadTranscript(id: number) {
    delete failed.value[id];
    const res = await jsonRequest<{ transcript: string }>(
        `/ai-calling/history/${id}/transcript`,
    );

    if (res.ok) {
        transcripts.value[id] = res.data.transcript;
    } else {
        failed.value[id] = res.message;
    }
}

function toggle(s: Row) {
    open.value = open.value === s.id ? null : s.id;

    if (
        open.value === s.id &&
        s.has_transcript &&
        transcripts.value[s.id] === undefined
    ) {
        loadTranscript(s.id);
    }
}
const outcomes = [
    'interested',
    'appointment_booked',
    'appointment_requested',
    'callback',
    'not_interested',
    'voicemail',
    'no_answer',
    'opted_out',
    'wrong_number',
    'failed',
];

function filter(e: Event) {
    const v = (e.target as HTMLSelectElement).value;
    router.get('/ai-calling/history', v ? { outcome: v } : {}, {
        preserveState: true,
    });
}

/** A call the checks stopped never gets a result, so it must not look unfinished. */
const result = (s: Row) =>
    s.outcome ?? (s.status === 'skipped' ? 'not_called' : null);
const label = (o: string | null) => {
    const text = o ? o.replace(/_/g, ' ') : 'in progress';

    return text.charAt(0).toUpperCase() + text.slice(1);
};
const dur = (s: number | null) =>
    s ? `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` : '-';
const tone = (o: string | null) => {
    if (o === null) {
        return 'blue';
    }

    if (['interested', 'appointment_booked'].includes(o)) {
        return 'green';
    }

    if (['appointment_requested', 'callback'].includes(o)) {
        return 'amber';
    }

    return ['opted_out', 'wrong_number', 'failed'].includes(o) ? 'red' : 'grey';
};
const when = (iso: string) =>
    new Date(iso).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
const context = (s: Row) =>
    [
        s.company,
        s.campaign,
        s.agent
            ? `${s.agent}${s.agent_version ? ` v${s.agent_version}` : ''}`
            : null,
    ]
        .filter(Boolean)
        .join(' · ');

const insights = (s: Row) =>
    [
        {
            label: 'Main problem',
            text: s.main_problem,
            icon: MessageCircleQuestion,
        },
        { label: 'Objections', text: s.objections, icon: ShieldQuestion },
        { label: 'Next step', text: s.next_action, icon: ListChecks },
    ].filter((i) => i.text);

/** "Agent: …" / "User: …" transcripts read better as a conversation. Anything else is shown as it is. */
function turns(transcript: string) {
    const out: { agent: boolean; text: string }[] = [];

    for (const line of transcript.split('\n').map((l) => l.trim())) {
        if (!line) {
            continue;
        }

        const match = line.match(/^(Agent|User):\s*(.*)$/i);

        if (match) {
            out.push({
                agent: match[1].toLowerCase() === 'agent',
                text: match[2],
            });
        } else if (out.length) {
            out[out.length - 1].text += ` ${line}`;
        } else {
            return [];
        }
    }

    return out;
}
</script>

<template>
    <Head title="AI Call History" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-2xl font-semibold">
                <HistoryIcon class="size-6" /> Call History
            </h1>
            <AppSelect
                :value="props.outcome ?? ''"
                aria-label="Filter by outcome"
                class="h-10 min-w-52 rounded-lg border bg-background px-3 text-sm"
                @change="filter"
            >
                <option value="">All outcomes</option>
                <option v-for="o in outcomes" :key="o" :value="o">
                    {{ label(o) }}
                </option>
            </AppSelect>
        </div>
        <AiCallingTabs />

        <template v-if="!sessions.data.length">
            <HeroPanel
                v-if="outcome"
                title="No calls with this outcome"
                text="Try another outcome, or look at every call."
            >
                <template #actions>
                    <Button as-child
                        ><Link href="/ai-calling/history"
                            >Show all calls</Link
                        ></Button
                    >
                </template>
            </HeroPanel>
            <HeroPanel
                v-else
                title="No calls yet"
                text="Once your campaign starts calling, every call, summary and outcome is listed here."
            >
                <template #actions>
                    <Button as-child
                        ><Link href="/ai-calling/campaigns"
                            >Go to campaigns</Link
                        ></Button
                    >
                </template>
            </HeroPanel>
        </template>

        <div class="space-y-3">
            <article
                v-for="s in sessions.data"
                :key="s.id"
                class="overflow-hidden rounded-2xl border bg-card shadow-sm transition hover:shadow-md"
                :class="{ 'ring-2 ring-primary/20': open === s.id }"
            >
                <button
                    type="button"
                    class="flex w-full flex-wrap items-center gap-3 p-4 text-left transition hover:bg-muted/40"
                    :aria-expanded="open === s.id"
                    @click="toggle(s)"
                >
                    <img
                        :src="voiceAvatar(s.agent_template ?? undefined)"
                        alt=""
                        class="size-11 shrink-0 rounded-full object-cover shadow ring-2 ring-card"
                    />
                    <span class="min-w-40 flex-1">
                        <span class="block truncate text-sm font-semibold">{{
                            s.contact
                        }}</span>
                        <span
                            class="block truncate text-xs text-muted-foreground"
                            >{{ context(s) }}</span
                        >
                    </span>
                    <StatusPill v-if="s.is_test" tone="blue"
                        >Test call</StatusPill
                    >
                    <StatusPill
                        :tone="tone(result(s))"
                        :pulse="result(s) === null"
                        >{{ label(result(s)) }}</StatusPill
                    >
                    <span class="flex w-32 items-center justify-end">
                        <InterestMeter
                            v-if="s.interest_score !== null"
                            :score="s.interest_score"
                        />
                    </span>
                    <span class="w-28 text-right text-xs text-muted-foreground">
                        <span
                            class="flex items-center justify-end gap-1 font-medium text-foreground tabular-nums"
                            ><Headphones
                                v-if="s.has_recording"
                                class="mr-1 size-3.5 text-primary"
                                role="img"
                                aria-label="Has a recording"
                            /><Clock class="size-3.5" />
                            {{ dur(s.duration_seconds) }}</span
                        >
                        {{ when(s.created_at) }}
                    </span>
                    <ChevronDown
                        class="size-4 shrink-0 text-muted-foreground transition-transform"
                        :class="{ 'rotate-180': open === s.id }"
                    />
                </button>

                <div
                    v-if="open === s.id"
                    class="space-y-4 border-t p-4 text-sm"
                >
                    <div
                        v-if="s.summary"
                        class="rounded-xl border border-primary/20 bg-primary/5 p-4"
                    >
                        <div class="mb-1 text-xs font-semibold text-primary">
                            Summary
                        </div>
                        {{ s.summary }}
                    </div>
                    <div
                        v-if="insights(s).length"
                        class="grid gap-3 md:grid-cols-3"
                    >
                        <div
                            v-for="i in insights(s)"
                            :key="i.label"
                            class="rounded-xl bg-muted/60 p-3"
                        >
                            <div
                                class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-muted-foreground"
                            >
                                <component :is="i.icon" class="size-4" />
                                {{ i.label }}
                            </div>
                            {{ i.text }}
                        </div>
                    </div>
                    <div v-if="s.has_recording">
                        <div
                            class="mb-2 text-xs font-semibold text-muted-foreground"
                        >
                            Recording
                        </div>
                        <RecordingPlayer
                            :src="`/ai-calling/history/${s.id}/recording`"
                            :seconds="s.duration_seconds"
                        />
                    </div>
                    <p
                        v-else-if="s.duration_seconds"
                        class="text-xs text-muted-foreground"
                    >
                        No recording was saved for this call.
                    </p>
                    <div v-if="s.has_transcript">
                        <div
                            class="mb-2 text-xs font-semibold text-muted-foreground"
                        >
                            Transcript
                        </div>
                        <p
                            v-if="failed[s.id]"
                            role="alert"
                            class="text-sm text-destructive"
                        >
                            {{ failed[s.id] }}
                            <Button
                                type="button"
                                variant="link"
                                class="px-1"
                                @click="loadTranscript(s.id)"
                                >Try again</Button
                            >
                        </p>
                        <div
                            v-else-if="transcripts[s.id] === undefined"
                            role="status"
                            aria-label="Loading the transcript"
                            class="h-20 animate-pulse rounded-xl bg-muted"
                        />
                        <div
                            v-else-if="turns(transcripts[s.id]).length"
                            class="max-h-96 space-y-2 overflow-auto rounded-xl border bg-background p-3"
                        >
                            <div
                                v-for="(t, i) in turns(transcripts[s.id])"
                                :key="i"
                                class="flex"
                                :class="
                                    t.agent ? 'justify-start' : 'justify-end'
                                "
                            >
                                <div
                                    class="max-w-[85%] rounded-2xl px-3 py-2"
                                    :class="
                                        t.agent
                                            ? 'rounded-bl-sm bg-muted'
                                            : 'rounded-br-sm bg-primary text-primary-foreground'
                                    "
                                >
                                    <span class="sr-only">{{
                                        t.agent ? 'Agent:' : 'Contact:'
                                    }}</span>
                                    {{ t.text }}
                                </div>
                            </div>
                        </div>
                        <pre
                            v-else
                            class="max-h-72 overflow-auto rounded-xl bg-muted p-3 text-xs whitespace-pre-wrap"
                            >{{ transcripts[s.id] }}</pre
                        >
                    </div>
                    <div
                        v-if="
                            !s.summary && !s.has_transcript && !s.has_recording
                        "
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            ['failed', 'skipped'].includes(s.status)
                                ? 'This call did not connect.'
                                : 'Analysis will appear here shortly after the call ends.'
                        }}
                    </div>
                </div>
            </article>
        </div>

        <PageLinks :links="sessions.links" />
    </div>
</template>
