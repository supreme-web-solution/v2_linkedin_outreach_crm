<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import HeroPanel from '@/components/ai-calling/HeroPanel.vue';
import NumberCard from '@/components/ai-calling/NumberCard.vue';
import NumberPicker from '@/components/ai-calling/NumberPicker.vue';
import StatCard from '@/components/ai-calling/StatCard.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import {
    ArrowRight,
    CalendarCheck,
    Check,
    ChevronDown,
    Mic,
    OctagonAlert,
    Phone,
    PhoneCall,
    PhoneIncoming,
    PhoneOff,
    PhoneOutgoing,
    Play,
    SlidersHorizontal,
    Star,
} from '@lucide/vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
        ],
    },
});

const props = defineProps<{
    usage: {
        balance: number;
        minutes: number;
        calls: number;
        low: boolean;
        unlimited: boolean;
    };
    kill_switch: boolean;
    recording_enabled: boolean;
    call_emails: boolean;
    health: { last_event_at: string | null };
    stats: {
        attempted: number;
        answered: number;
        interested: number;
        appointments: number;
        opt_outs: number;
        in_progress: number;
    };
    setup: {
        ready: boolean;
        numbers: number;
        agents: number;
        campaigns: number;
        credits: boolean;
    };
    numbers: {
        id: number;
        e164: string;
        label: string | null;
        status: string;
        forward_to: string | null;
    }[];
    shared_numbers?: boolean;
    callback_number?: string | null;
    daily_allowance?: { limit: number; used: number } | null;
    own_numbers?: {
        id: number;
        e164: string;
        label: string | null;
        status: string;
        forward_to: string | null;
    }[];
}>();

const callback = useForm({ callback_number: props.callback_number ?? '' });
function saveCallback() {
    callback.put('/ai-calling/callback-number', { preserveScroll: true });
}

const steps = computed(() => [
    {
        done: props.setup.numbers > 0,
        label: 'Get a phone number',
        hint: 'The number your AI agent will call from.',
    },
    {
        done: props.setup.agents > 0,
        label: 'Create your voice agent',
        hint: 'Pick a caller, name it, publish.',
        href: '/ai-calling/agents',
        cta: 'Create agent',
    },
    {
        done: props.setup.campaigns > 0,
        label: 'Launch a campaign',
        hint: 'Add people, then start.',
        href: '/ai-calling/campaigns',
        cta: 'Create campaign',
    },
    ...(props.usage.unlimited
        ? []
        : [
              {
                  done: props.setup.credits,
                  label: 'Add calling credits',
                  hint: 'Calls run while your balance is above zero.',
                  href: '/ai-calling/credits',
                  cta: 'See credits',
              },
          ]),
]);
const doneCount = computed(() => steps.value.filter((s) => s.done).length);
const allDone = computed(() => doneCount.value === steps.value.length);
const currentStep = computed(() => steps.value.findIndex((s) => !s.done));

const hero = computed(() => {
    if (props.kill_switch) {
        return {
            title: 'Calling is stopped',
            text: 'No calls are being placed until you resume.',
        };
    }

    if (!allDone.value) {
        return {
            title: 'Let’s get your AI agent calling',
            text: `${doneCount.value} of ${steps.value.length} steps done.`,
        };
    }

    return {
        title: 'Your AI agent is ready',
        text: props.stats.in_progress
            ? `${props.stats.in_progress} ${props.stats.in_progress === 1 ? 'call' : 'calls'} happening now.`
            : 'Calls run inside your campaign hours.',
    };
});

function toggleKill() {
    const next = !props.kill_switch;

    if (
        next &&
        !confirm('Stop ALL AI calling for your organization right now?')
    ) {
        return;
    }

    router.post(
        '/ai-calling/kill-switch',
        { on: next },
        { preserveScroll: true },
    );
}

function toggleRecording() {
    const next = !props.recording_enabled;

    if (
        next &&
        !confirm(
            'Enable call recording? Recording laws vary by country; you are responsible for obtaining any required consent.',
        )
    ) {
        return;
    }

    router.post(
        '/ai-calling/recording',
        { on: next },
        { preserveScroll: true },
    );
}

function setCallEmails(on: boolean) {
    router.post('/ai-calling/call-emails', { on }, { preserveScroll: true });
}

const statCards = [
    {
        key: 'attempted',
        label: 'Calls attempted',
        icon: PhoneOutgoing,
        tone: 'blue',
    },
    { key: 'answered', label: 'Answered', icon: PhoneIncoming, tone: 'sky' },
    { key: 'interested', label: 'Qualified', icon: Star, tone: 'violet' },
    {
        key: 'appointments',
        label: 'Appointments booked',
        icon: CalendarCheck,
        tone: 'emerald',
    },
    { key: 'opt_outs', label: 'Opt-outs', icon: PhoneOff, tone: 'rose' },
    {
        key: 'in_progress',
        label: 'In progress now',
        icon: PhoneCall,
        tone: 'amber',
    },
] as const;
</script>

<template>
    <Head title="AI Calling" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-2xl font-semibold">
                <Phone class="size-6" /> AI Calling
            </h1>
            <Button
                :variant="kill_switch ? 'default' : 'destructive'"
                @click="toggleKill"
            >
                <component
                    :is="kill_switch ? Play : OctagonAlert"
                    class="size-4"
                />
                {{ kill_switch ? 'Resume calling' : 'Emergency stop' }}
            </Button>
        </div>

        <AiCallingTabs />

        <div class="space-y-6">
            <HeroPanel :title="hero.title" :text="hero.text">
                <div
                    v-if="!allDone && !kill_switch"
                    class="mt-3 h-1.5 max-w-xs overflow-hidden rounded-full bg-white/10"
                    role="progressbar"
                    :aria-valuenow="doneCount"
                    aria-valuemin="0"
                    :aria-valuemax="steps.length"
                >
                    <div
                        class="h-full rounded-full bg-blue-400 transition-all duration-500"
                        :style="{
                            width: `${(doneCount / steps.length) * 100}%`,
                        }"
                    />
                </div>
                <div
                    class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-white/60"
                >
                    <span
                        >Last update:
                        {{
                            health.last_event_at
                                ? new Date(
                                      health.last_event_at,
                                  ).toLocaleString()
                                : 'none yet'
                        }}</span
                    >
                </div>
                <template #actions>
                    <Link
                        href="/ai-calling/credits"
                        class="block min-w-36 rounded-xl bg-white/10 px-5 py-3 text-center ring-1 ring-white/10 transition hover:bg-white/15"
                    >
                        <div class="text-xs text-white/60">Calling credits</div>
                        <div
                            class="text-2xl font-semibold"
                            :class="{ 'text-rose-300': usage.low }"
                        >
                            {{
                                usage.unlimited
                                    ? 'Unlimited'
                                    : usage.balance.toLocaleString()
                            }}
                        </div>
                        <div class="text-xs text-white/60">
                            {{
                                usage.low
                                    ? 'Low balance'
                                    : `${usage.minutes} min used`
                            }}
                        </div>
                    </Link>
                </template>
            </HeroPanel>

            <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <StatCard
                    v-for="c in statCards"
                    :key="c.key"
                    :icon="c.icon"
                    :tone="c.tone"
                    :label="c.label"
                    :value="stats[c.key]"
                />
            </div>

            <section
                v-if="!allDone"
                class="rounded-2xl border bg-card p-5 shadow-sm"
            >
                <h2 class="mb-4 text-lg font-semibold">Get started</h2>
                <div
                    v-if="!setup.ready"
                    class="mb-4 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300"
                >
                    AI Calling is not switched on for your workspace yet. Please
                    contact support.
                </div>
                <ol>
                    <li
                        v-for="(s, i) in steps"
                        :key="s.label"
                        class="relative flex gap-4 pb-5 last:pb-0"
                    >
                        <span
                            v-if="i < steps.length - 1"
                            class="absolute top-9 bottom-1 left-4 w-px"
                            :class="s.done ? 'bg-emerald-500' : 'bg-border'"
                            aria-hidden="true"
                        />
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-semibold"
                            :class="
                                s.done
                                    ? 'bg-emerald-500 text-white'
                                    : i === currentStep
                                      ? 'bg-primary text-primary-foreground ring-4 ring-primary/20'
                                      : 'bg-muted text-muted-foreground'
                            "
                        >
                            <Check v-if="s.done" class="size-4" />
                            <template v-else>{{ i + 1 }}</template>
                        </span>
                        <div
                            class="min-w-0 flex-1"
                            :class="
                                !s.done && i === currentStep
                                    ? 'rounded-xl border border-primary/20 bg-primary/5 p-4'
                                    : 'pt-1'
                            "
                        >
                            <div
                                class="text-sm font-semibold"
                                :class="
                                    s.done
                                        ? 'text-muted-foreground line-through'
                                        : ''
                                "
                            >
                                {{ s.label }}
                            </div>
                            <div
                                v-if="!s.done"
                                class="text-xs text-muted-foreground"
                            >
                                {{ s.hint }}
                            </div>
                            <div v-if="!s.done && i === 0" class="mt-3">
                                <NumberPicker :disabled="!setup.ready" />
                            </div>
                            <Button
                                v-else-if="!s.done && s.href"
                                as-child
                                size="sm"
                                class="mt-3"
                            >
                                <Link :href="s.href"
                                    >{{ s.cta }} <ArrowRight class="size-4"
                                /></Link>
                            </Button>
                        </div>
                    </li>
                </ol>
            </section>

            <section
                v-if="numbers.length || allDone"
                class="rounded-2xl border bg-card p-5 shadow-sm"
            >
                <h2 class="mb-3 text-lg font-semibold">
                    {{
                        shared_numbers
                            ? 'Numbers your calls come from'
                            : 'Your phone numbers'
                    }}
                </h2>
                <p
                    v-if="shared_numbers"
                    class="mb-3 text-sm text-muted-foreground"
                >
                    These numbers are provided for you. Your agents and
                    campaigns use them automatically, so there is nothing to
                    set up.
                </p>
                <div
                    v-if="daily_allowance"
                    class="mb-4 rounded-xl border bg-background p-3"
                >
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-medium">Calls today</span>
                        <span class="tabular-nums text-muted-foreground"
                            >{{ Math.min(daily_allowance.used, daily_allowance.limit) }}
                            of {{ daily_allowance.limit }}</span
                        >
                    </div>
                    <div class="mt-2 h-2 overflow-hidden rounded-full bg-muted">
                        <div
                            class="h-full rounded-full bg-primary"
                            :style="{
                                width:
                                    Math.min(
                                        100,
                                        (daily_allowance.used / daily_allowance.limit) * 100,
                                    ) + '%',
                            }"
                        ></div>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Test calls do not count. When you reach the limit,
                        campaigns pause and carry on tomorrow.
                    </p>
                </div>
                <form
                    v-if="shared_numbers"
                    class="mb-4 rounded-xl border bg-background p-3"
                    @submit.prevent="saveCallback"
                >
                    <label
                        class="mb-1 block text-sm font-medium"
                        for="callback-number"
                        >When someone calls back, put them through to</label
                    >
                    <div class="flex flex-wrap items-center gap-2">
                        <input
                            id="callback-number"
                            v-model="callback.callback_number"
                            placeholder="+234 801 234 5678"
                            class="h-9 w-64 rounded-md border bg-background px-3 text-sm"
                        />
                        <Button
                            type="submit"
                            size="sm"
                            :disabled="callback.processing"
                            >Save</Button
                        >
                    </div>
                    <p
                        v-if="callback.errors.callback_number"
                        class="mt-1 text-xs text-red-600 dark:text-red-400"
                    >
                        {{ callback.errors.callback_number }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Include the country code. Leave empty if you do not want
                        callbacks put through.
                    </p>
                </form>
                <ul
                    v-if="numbers.length && shared_numbers"
                    class="mb-2 grid gap-3 md:grid-cols-2"
                >
                    <li
                        v-for="n in numbers"
                        :key="n.id"
                        class="rounded-xl border bg-background p-3 text-sm"
                    >
                        <div class="font-medium tabular-nums">{{ n.e164 }}</div>
                        <div
                            v-if="n.label"
                            class="text-xs text-muted-foreground"
                        >
                            {{ n.label }}
                        </div>
                    </li>
                </ul>
                <ul
                    v-else-if="numbers.length"
                    class="mb-4 grid gap-3 md:grid-cols-2"
                >
                    <NumberCard v-for="n in numbers" :key="n.id" :number="n" />
                </ul>
                <div
                    v-if="numbers.length && setup.ready && !shared_numbers"
                    class="border-t pt-4"
                >
                    <div class="mb-2 text-sm font-medium">
                        Add another number
                    </div>
                    <!-- Looked up afresh when a number is added or removed. -->
                    <NumberPicker
                        :key="numbers.length"
                        :disabled="!setup.ready"
                    />
                </div>
                <div
                    v-if="!numbers.length"
                    class="text-sm text-muted-foreground"
                >
                    No numbers yet.
                </div>
            </section>

            <section
                class="flex flex-col gap-4 rounded-2xl border bg-card p-5 shadow-sm sm:flex-row sm:items-center"
            >
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-xl"
                    :class="
                        recording_enabled
                            ? 'bg-rose-500/10 text-rose-600'
                            : 'bg-primary/10 text-primary'
                    "
                >
                    <Mic class="size-5" />
                </span>
                <div class="min-w-0 flex-1">
                    <h2 class="font-semibold">Call recording</h2>
                    <p class="text-sm text-muted-foreground">
                        Transcripts and summaries work either way. Republish
                        agents after changing.
                    </p>
                </div>
                <Button
                    size="sm"
                    class="shrink-0 self-start sm:self-center"
                    @click="toggleRecording"
                >
                    {{
                        recording_enabled
                            ? 'Recording is ON. Turn off'
                            : 'Recording is OFF. Turn on'
                    }}
                </Button>
            </section>

            <details class="group rounded-2xl border bg-card shadow-sm">
                <summary
                    class="flex cursor-pointer list-none items-center gap-2 rounded-2xl px-5 py-3 text-sm font-medium text-muted-foreground hover:text-foreground [&::-webkit-details-marker]:hidden"
                >
                    <SlidersHorizontal class="size-4" />
                    <span class="flex-1">More settings</span>
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                    />
                </summary>
                <div class="flex items-center gap-4 border-t px-5 py-4">
                    <Switch
                        id="call-emails"
                        :model-value="call_emails"
                        @update:model-value="setCallEmails"
                    />
                    <label for="call-emails" class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold"
                            >Email me after every call</span
                        >
                        <span class="block text-xs text-muted-foreground"
                            >One email for each of your calls, answered or
                            not.</span
                        >
                    </label>
                </div>
            </details>
        </div>
    </div>
</template>
