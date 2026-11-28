<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { CheckCircle2, Circle, OctagonAlert, Phone } from '@lucide/vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import NumberPicker from '@/components/ai-calling/NumberPicker.vue';
import { Button } from '@/components/ui/button';
import { computed } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
        ],
    },
});

const props = defineProps<{
    usage: { balance: number; minutes: number; calls: number; low: boolean; unlimited: boolean };
    kill_switch: boolean;
    recording_enabled: boolean;
    health: { last_event_at: string | null; needs_attention: number };
    stats: { attempted: number; answered: number; interested: number; appointments: number; opt_outs: number; in_progress: number };
    setup: { ready: boolean; numbers: number; agents: number; campaigns: number; credits: boolean };
    numbers: { id: number; e164: string; label: string | null; status: string; last_error: string | null }[];
}>();

const steps = computed(() => [
    { done: props.setup.numbers > 0, label: 'Get a phone number', hint: 'The number your AI agent will call from.' },
    { done: props.setup.agents > 0, label: 'Create your voice agent', hint: 'Pick a template, add your business facts, publish.', href: '/ai-calling/agents', cta: 'Create agent' },
    { done: props.setup.campaigns > 0, label: 'Launch a campaign', hint: 'Choose your agent, add contacts who agreed to be called, start.', href: '/ai-calling/campaigns', cta: 'Create campaign' },
    ...(props.usage.unlimited ? [] : [{ done: props.setup.credits, label: 'Add calling credits', hint: 'Calls run while your balance is above zero.', href: '/ai-calling/credits', cta: 'See credits' }]),
]);
const allDone = computed(() => steps.value.every((s) => s.done));
const currentStep = computed(() => steps.value.findIndex((s) => !s.done));

function toggleKill() {
    const next = !props.kill_switch;
    if (next && !confirm('Stop ALL AI calling for your organization right now?')) return;
    router.post('/ai-calling/kill-switch', { on: next }, { preserveScroll: true });
}

function toggleRecording() {
    const next = !props.recording_enabled;
    if (next && !confirm('Enable call recording? Recording laws vary by country; you are responsible for obtaining any required consent.')) return;
    router.post('/ai-calling/recording', { on: next }, { preserveScroll: true });
}

const statCards = [
    { key: 'attempted', label: 'Calls attempted' },
    { key: 'answered', label: 'Answered' },
    { key: 'interested', label: 'Qualified' },
    { key: 'appointments', label: 'Appointments booked' },
    { key: 'opt_outs', label: 'Opt-outs' },
    { key: 'in_progress', label: 'In progress now' },
] as const;
</script>

<template>
    <Head title="AI Calling" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="flex items-center gap-2 text-2xl font-semibold"><Phone class="size-6" /> AI Calling</h1>
                <p class="text-sm text-muted-foreground">AI voice agents that call opted-in leads, qualify them and book appointments.</p>
            </div>
            <Button :variant="kill_switch ? 'default' : 'destructive'" @click="toggleKill">
                <OctagonAlert class="mr-2 size-4" />
                {{ kill_switch ? 'Resume calling' : 'Emergency stop' }}
            </Button>
        </div>

        <AiCallingTabs />

        <div class="mb-4 flex flex-wrap items-center gap-x-6 gap-y-1 text-xs text-muted-foreground">
            <span>
                Last update from the calling system:
                <strong class="text-foreground">{{ health.last_event_at ? new Date(health.last_event_at).toLocaleString() : 'never (no call events yet)' }}</strong>
            </span>
            <Link v-if="health.needs_attention > 0" href="/ai-calling/activity?severity=error" class="font-medium text-red-600">
                {{ health.needs_attention }} {{ health.needs_attention === 1 ? 'error needs' : 'errors need' }} attention
            </Link>
            <span v-else>No errors in the last 7 days</span>
        </div>

        <div v-if="kill_switch" class="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 p-3 text-sm">
            Emergency stop is active. No AI calls are being placed.
        </div>

        <div class="mb-6 grid gap-3 md:grid-cols-4">
            <div class="rounded-lg border bg-card p-4 md:col-span-1">
                <div class="text-xs text-muted-foreground">Calling credits</div>
                <div class="mt-1 text-3xl font-semibold" :class="usage.low ? 'text-destructive' : ''">{{ usage.unlimited ? 'Unlimited' : usage.balance.toLocaleString() }}</div>
                <div v-if="usage.low" class="mt-1 text-xs text-destructive">Low balance. Calls pause at zero.</div>
                <div class="mt-2 text-xs text-muted-foreground">{{ usage.minutes }} min used · {{ usage.calls }} calls completed</div>
            </div>
            <div v-for="c in statCards.slice(0, 3)" :key="c.key" class="rounded-lg border bg-card p-4">
                <div class="text-xs text-muted-foreground">{{ c.label }}</div>
                <div class="mt-1 text-3xl font-semibold">{{ stats[c.key] }}</div>
            </div>
        </div>
        <div class="mb-8 grid gap-3 md:grid-cols-3">
            <div v-for="c in statCards.slice(3)" :key="c.key" class="rounded-lg border bg-card p-4">
                <div class="text-xs text-muted-foreground">{{ c.label }}</div>
                <div class="mt-1 text-2xl font-semibold">{{ stats[c.key] }}</div>
            </div>
        </div>

        <div class="grid gap-6 md:grid-cols-2">
            <section v-if="!allDone" class="rounded-lg border bg-card p-4 md:col-span-2">
                <h2 class="mb-1 font-medium">Get started</h2>
                <p class="mb-4 text-xs text-muted-foreground">{{ steps.length === 4 ? 'Four' : 'Three' }} quick steps and your AI agent is calling.</p>
                <div v-if="!setup.ready" class="mb-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300">
                    AI Calling is not switched on for your workspace yet. Please contact support.
                </div>
                <ol class="space-y-4">
                    <li v-for="(s, i) in steps" :key="s.label" class="flex gap-3">
                        <CheckCircle2 v-if="s.done" class="mt-0.5 size-5 shrink-0 text-green-600" />
                        <Circle v-else class="mt-0.5 size-5 shrink-0" :class="i === currentStep ? 'text-primary' : 'text-muted-foreground'" />
                        <div class="min-w-0 flex-1">
                            <div class="text-sm font-medium" :class="s.done ? 'text-muted-foreground line-through' : ''">{{ s.label }}</div>
                            <div v-if="!s.done" class="text-xs text-muted-foreground">{{ s.hint }}</div>
                            <div v-if="!s.done && i === currentStep" class="mt-3">
                                <NumberPicker v-if="i === 0" :disabled="!setup.ready" />
                                <Button v-else-if="s.href" as-child size="sm"><Link :href="s.href">{{ s.cta }}</Link></Button>
                            </div>
                        </div>
                    </li>
                </ol>
            </section>

            <section class="rounded-lg border bg-card p-4 md:col-span-2">
                <h2 class="mb-1 font-medium">Call recording</h2>
                <p class="mb-3 text-xs text-muted-foreground">
                    Off by default. Transcripts and summaries still work without recordings. After changing this, republish your agents.
                </p>
                <Button size="sm" :variant="recording_enabled ? 'default' : 'outline'" @click="toggleRecording">
                    {{ recording_enabled ? 'Recording is ON. Turn off' : 'Recording is OFF. Turn on' }}
                </Button>
            </section>

            <section v-if="numbers.length || allDone" class="rounded-lg border bg-card p-4 md:col-span-2">
                <h2 class="mb-3 font-medium">Your phone numbers</h2>
                <ul v-if="numbers.length" class="mb-4 space-y-2 text-sm">
                    <li v-for="n in numbers" :key="n.id" class="flex items-center justify-between rounded border px-3 py-2">
                        <span>{{ n.e164 }} <span v-if="n.label" class="text-muted-foreground">· {{ n.label }}</span></span>
                        <span :class="n.status === 'active' ? 'text-green-600' : n.status === 'error' ? 'text-destructive' : 'text-muted-foreground'">
                            {{ n.status === 'active' ? 'Ready' : n.status === 'error' ? 'Needs attention. Contact support' : 'Setting up' }}
                        </span>
                    </li>
                </ul>
                <div v-if="numbers.length" class="border-t pt-3">
                    <div class="mb-2 text-xs text-muted-foreground">Add another number</div>
                    <NumberPicker :disabled="!setup.ready" />
                </div>
                <div v-else-if="allDone" class="text-sm text-muted-foreground">No numbers yet.</div>
            </section>
        </div>
    </div>
</template>
