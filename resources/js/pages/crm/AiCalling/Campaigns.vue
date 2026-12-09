<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AddPeopleDialog from '@/components/ai-calling/AddPeopleDialog.vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import HeroPanel from '@/components/ai-calling/HeroPanel.vue';
import LeadPicker from '@/components/ai-calling/LeadPicker.vue';
import type { LeadChoice } from '@/components/ai-calling/LeadPicker.vue';
import PageLinks from '@/components/ai-calling/PageLinks.vue';
import RestartCampaignDialog from '@/components/ai-calling/RestartCampaignDialog.vue';
import StatusPill from '@/components/ai-calling/StatusPill.vue';
import TestCallDialog from '@/components/ai-calling/TestCallDialog.vue';
import SearchableSelect from '@/components/crm/SearchableSelect.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { voiceAvatar, voicePersona } from '@/lib/voiceAgents';
import {
    CalendarCheck,
    Check,
    ChevronDown,
    Clock,
    Megaphone,
    Pause,
    PhoneCall,
    Play,
    Plus,
    Repeat,
    SlidersHorizontal,
    Square,
    Star,
    Ticket,
    Trash2,
    UserPlus,
    X,
} from '@lucide/vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Campaigns', href: '/ai-calling/campaigns' },
        ],
    },
});

interface Campaign {
    id: number;
    name: string;
    status: string;
    objective: string;
    phone_number_id: number | null;
    agent: {
        id: number;
        name: string;
        template?: string;
        status?: string;
    } | null;
    phone_number: { status: string } | null;
    contacts_total: number;
    contacts_pending: number;
    contacts_excluded: number;
    contacts_waiting: number;
    contacts_finished: number;
    calls_total: number;
    calls_answered: number;
    qualified: number;
    calling_hours_start: string;
    calling_hours_end: string;
    timezone: string;
}

const props = defineProps<{
    campaigns: {
        data: Campaign[];
        total: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    agents: {
        id: number;
        name: string;
        business_name: string;
        template?: string;
    }[];
    numbers: { id: number; e164: string; label: string | null }[];
    shared_numbers?: boolean;
    defaults: Record<string, any>;
    timezone: string;
    timezones: { value: string; label: string; sublabel: string }[];
}>();

const ready = computed(
    () => props.agents.length > 0 && props.numbers.length > 0,
);
const showForm = ref(props.campaigns.total === 0);
/** The saved time zone if there is one, otherwise the one this computer is in. */
const startingZone =
    [
        props.timezone === 'UTC' ? '' : props.timezone,
        Intl.DateTimeFormat().resolvedOptions().timeZone,
    ].find((zone) => props.timezones.some((t) => t.value === zone)) ?? 'UTC';

const form = useForm({
    name: '',
    agent_id: props.agents[0]?.id ?? '',
    phone_number_id: props.numbers[0]?.id ?? '',
    objective: 'lead_qualification',
    timezone: startingZone,
    calling_hours_start: props.defaults.calling_hours_start as string,
    calling_hours_end: props.defaults.calling_hours_end as string,
    calling_days: [...(props.defaults.calling_days as number[])],
    max_concurrent: props.defaults.max_concurrent as number,
    daily_call_limit: props.defaults.daily_call_limit as number,
    max_attempts: props.defaults.max_attempts as number,
    retry_interval_minutes: props.defaults.retry_interval_minutes as number,
    max_call_seconds: props.defaults.max_call_seconds as number,
    lists: [] as LeadChoice[],
});
// Remounts the list picker after a campaign is created.
const round = ref(0);
const moreOpen = ref(false);

const objectives = [
    { value: 'lead_qualification', label: 'Qualify leads', icon: Star },
    {
        value: 'appointment_booking',
        label: 'Book appointments',
        icon: CalendarCheck,
    },
    { value: 'follow_up', label: 'Follow up', icon: Repeat },
    { value: 'event_registration', label: 'Event sign-ups', icon: Ticket },
];
const objectiveLabel = (value: string) =>
    objectives.find((o) => o.value === value)?.label ??
    value.replace(/_/g, ' ');

const dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

function toggleDay(d: number) {
    const i = form.calling_days.indexOf(d);

    if (i >= 0) {
        form.calling_days.splice(i, 1);
    } else {
        form.calling_days.push(d);
    }
}

const advanced = [
    'max_concurrent',
    'daily_call_limit',
    'max_attempts',
    'retry_interval_minutes',
    'max_call_seconds',
    'timezone',
];

function submit() {
    // Calling numbers are provided for everyone, so the campaign names none.
    form.transform((data) => ({
        ...data,
        phone_number_id: props.shared_numbers ? null : data.phone_number_id,
    })).post('/ai-calling/campaigns', {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
            form.reset('name', 'lists');
            round.value++;
        },
        onError: (errors) => {
            moreOpen.value =
                moreOpen.value || advanced.some((k) => k in errors);
        },
    });
}

const addingTo = ref<Campaign | null>(null);
// Separate from the campaign, so the window keeps its contents while it closes.
const addOpen = ref(false);

function addPeople(c: Campaign) {
    addingTo.value = c;
    addOpen.value = true;
}

const restartId = ref<number>();
const restartOpen = ref(false);
// Looked up by id so the window shows the latest counts.
const restarting = computed(
    () => props.campaigns.data.find((c) => c.id === restartId.value) ?? null,
);

function restart(c: Campaign) {
    restartId.value = c.id;
    restartOpen.value = true;
}

/** Adding people is the next step when there is nobody to call. */
const needsPeople = (c: Campaign) =>
    !c.contacts_total || (c.status === 'stopped' && !c.contacts_waiting);

const testOpen = ref(false);
const testWith = ref<{ agentId?: number; numberId?: number }>({});
const canTest = (c: Campaign) =>
    props.agents.some((a) => a.id === c.agent?.id) && props.numbers.length > 0;

function testCall(c?: Campaign) {
    testWith.value = {
        agentId: c?.agent?.id,
        numberId: c?.phone_number_id ?? undefined,
    };
    testOpen.value = true;
}

// Only campaigns that cannot place calls can be deleted.
const deletable = (c: Campaign) =>
    ['draft', 'stopped', 'completed'].includes(c.status);
const selectedIds = ref<number[]>([]);

function toggleSelected(id: number) {
    selectedIds.value = selectedIds.value.includes(id)
        ? selectedIds.value.filter((x) => x !== id)
        : [...selectedIds.value, id];
}

function deleteCampaign(c: Campaign) {
    if (
        !confirm(
            `Delete "${c.name}"? Its call history stays in the activity log.`,
        )
    ) {
        return;
    }

    router.delete(`/ai-calling/campaigns/${c.id}`, { preserveScroll: true });
}

function deleteSelected() {
    if (
        !selectedIds.value.length ||
        !confirm(
            `Delete ${selectedIds.value.length} campaign(s)? Any that are running or paused are skipped.`,
        )
    ) {
        return;
    }

    router.post(
        '/ai-calling/campaigns/bulk-delete',
        { ids: selectedIds.value },
        {
            preserveScroll: true,
            onSuccess: () => (selectedIds.value = []),
        },
    );
}

function act(c: Campaign, action: 'start' | 'pause' | 'resume' | 'stop') {
    if (
        action === 'stop' &&
        !confirm(
            'Stop this campaign? Calls already in progress will finish. You can restart it later.',
        )
    ) {
        return;
    }

    router.post(
        `/ai-calling/campaigns/${c.id}/status`,
        { action },
        { preserveScroll: true },
    );
}

const statusTone = (status: string) =>
    (
        ({
            running: 'green',
            paused: 'amber',
            stopped: 'red',
            completed: 'blue',
        }) as const
    )[status as 'running'] ?? 'grey';

/** Share of contacts that are no longer waiting to be called. */
const progress = (c: Campaign) =>
    c.contacts_total
        ? Math.round(
              ((c.contacts_total - c.contacts_pending) / c.contacts_total) *
                  100,
          )
        : 0;

const tiles = (c: Campaign) => [
    { label: 'People', value: c.contacts_total },
    { label: 'Waiting', value: c.contacts_pending },
    { label: 'Excluded', value: c.contacts_excluded },
    { label: 'Calls', value: c.calls_total },
    { label: 'Answered', value: c.calls_answered },
    { label: 'Qualified', value: c.qualified },
];

const field =
    'h-10 w-full rounded-lg border bg-background px-3 text-sm outline-none transition focus:border-primary focus:ring-2 focus:ring-primary/20';
const chip = (active: boolean) => [
    'inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-sm font-medium transition',
    active
        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
        : 'bg-background text-foreground/70 hover:border-primary/40 hover:text-foreground',
];
</script>

<template>
    <Head title="AI Calling Campaigns" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-2xl font-semibold">
                <Megaphone class="size-6" /> Campaigns
            </h1>
            <div v-if="ready" class="flex flex-wrap justify-end gap-2">
                <Button variant="outline" @click="testCall()">
                    <PhoneCall class="size-4" /> Test call
                </Button>
                <Button
                    v-if="campaigns.total"
                    :variant="showForm ? 'outline' : 'default'"
                    @click="showForm = !showForm"
                >
                    <component :is="showForm ? X : Plus" class="size-4" />
                    {{ showForm ? 'Close' : 'New campaign' }}
                </Button>
            </div>
        </div>
        <AiCallingTabs />

        <HeroPanel
            v-if="!ready"
            :title="
                !agents.length && !numbers.length
                    ? 'Two quick things first'
                    : 'One more thing first'
            "
            text="Then your first campaign is a minute away."
        >
            <ul class="mt-3 flex flex-wrap gap-2 text-sm">
                <li
                    v-for="need in [
                        {
                            done: agents.length > 0,
                            label: 'Published voice agent',
                        },
                        { done: numbers.length > 0, label: 'Phone number' },
                    ]"
                    :key="need.label"
                    class="flex items-center gap-2 rounded-full bg-white/10 px-3 py-1.5 ring-1 ring-white/10"
                >
                    <span
                        class="flex size-4 items-center justify-center rounded-full"
                        :class="
                            need.done
                                ? 'bg-emerald-500'
                                : 'border border-white/40'
                        "
                    >
                        <Check v-if="need.done" class="size-3" />
                    </span>
                    {{ need.label }}
                </li>
            </ul>
            <template #actions>
                <Button as-child
                    ><Link href="/ai-calling">Go to setup</Link></Button
                >
            </template>
        </HeroPanel>

        <form
            v-if="showForm && ready"
            class="mb-8 space-y-4"
            @submit.prevent="submit"
        >
            <section class="space-y-4 rounded-2xl border bg-card p-5 shadow-sm">
                <h2 class="text-lg font-semibold">
                    What is this campaign for?
                </h2>
                <input
                    v-model="form.name"
                    placeholder="Campaign name"
                    aria-label="Campaign name"
                    :class="field"
                    class="max-w-md"
                    required
                />
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="o in objectives"
                        :key="o.value"
                        type="button"
                        :aria-pressed="form.objective === o.value"
                        :class="chip(form.objective === o.value)"
                        @click="form.objective = o.value"
                    >
                        <component :is="o.icon" class="size-4" /> {{ o.label }}
                    </button>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm">
                <h2 id="campaign-caller" class="mb-3 text-lg font-semibold">
                    Who calls?
                </h2>
                <div
                    role="radiogroup"
                    aria-labelledby="campaign-caller"
                    class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <button
                        v-for="a in agents"
                        :key="a.id"
                        type="button"
                        role="radio"
                        :aria-checked="form.agent_id === a.id"
                        class="relative flex items-center gap-3 overflow-hidden rounded-xl border p-3 text-left transition hover:-translate-y-0.5 hover:shadow-md"
                        :class="
                            form.agent_id === a.id
                                ? 'border-primary shadow-md ring-2 ring-primary/30'
                                : 'hover:border-primary/40'
                        "
                        @click="form.agent_id = a.id"
                    >
                        <span
                            class="pointer-events-none absolute inset-0 bg-gradient-to-r to-transparent opacity-60"
                            :class="voicePersona(a.template).glow"
                        />
                        <img
                            :src="voiceAvatar(a.template)"
                            alt=""
                            class="relative size-12 shrink-0 rounded-full object-cover shadow ring-2 ring-card"
                        />
                        <span class="relative min-w-0 flex-1">
                            <span
                                class="block truncate text-sm font-semibold"
                                >{{ a.name }}</span
                            >
                            <span
                                class="block truncate text-xs text-muted-foreground"
                                >{{ a.business_name }}</span
                            >
                        </span>
                        <span
                            v-if="form.agent_id === a.id"
                            class="relative flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground"
                            ><Check class="size-4"
                        /></span>
                    </button>
                </div>
                <div v-if="!shared_numbers" class="mt-4 max-w-md">
                    <div class="mb-1.5 text-sm font-medium">Calls from</div>
                    <AppSelect
                        v-model="form.phone_number_id"
                        aria-label="Calls from"
                        class="h-10 w-full rounded-lg border bg-background px-3 text-sm"
                    >
                        <option v-for="n in numbers" :key="n.id" :value="n.id">
                            {{ n.e164 }}{{ n.label ? ' · ' + n.label : '' }}
                        </option>
                    </AppSelect>
                </div>
            </section>

            <section class="space-y-4 rounded-2xl border bg-card p-5 shadow-sm">
                <div>
                    <h2 class="text-lg font-semibold">Who should it call?</h2>
                    <p class="text-sm text-muted-foreground">
                        Pick lead lists, or single people. You can also add
                        people or upload a file later.
                    </p>
                </div>
                <LeadPicker :key="round" v-model="form.lists" />
            </section>

            <section class="space-y-4 rounded-2xl border bg-card p-5 shadow-sm">
                <h2 class="text-lg font-semibold">When can it call?</h2>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="(d, i) in dayNames"
                        :key="d"
                        type="button"
                        :aria-pressed="form.calling_days.includes(i + 1)"
                        :class="chip(form.calling_days.includes(i + 1))"
                        @click="toggleDay(i + 1)"
                    >
                        {{ d }}
                    </button>
                </div>
                <div class="grid max-w-md grid-cols-2 gap-3">
                    <label class="text-sm font-medium"
                        >From<input
                            v-model="form.calling_hours_start"
                            type="time"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <label class="text-sm font-medium"
                        >Until<input
                            v-model="form.calling_hours_end"
                            type="time"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                </div>
                <p
                    class="flex items-center gap-2 text-xs text-muted-foreground"
                >
                    <Clock class="size-4 shrink-0" /> Each contact’s own time
                    zone is used when known.
                </p>
            </section>

            <div class="rounded-2xl border bg-card shadow-sm">
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-2xl p-4 text-left hover:bg-muted/50"
                    :aria-expanded="moreOpen"
                    @click="moreOpen = !moreOpen"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                        ><SlidersHorizontal class="size-4"
                    /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold"
                            >Limits and retries</span
                        >
                        <span class="block text-xs text-muted-foreground"
                            >Up to {{ form.daily_call_limit }} calls a day ·
                            {{ form.max_attempts }}
                            {{ form.max_attempts === 1 ? 'try' : 'tries' }} per
                            contact</span
                        >
                    </span>
                    <ChevronDown
                        class="size-4 shrink-0 transition-transform"
                        :class="{ 'rotate-180': moreOpen }"
                    />
                </button>
                <div
                    v-show="moreOpen"
                    class="grid gap-3 px-4 pb-4 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <label class="text-sm font-medium"
                        >Calls at the same time<input
                            v-model.number="form.max_concurrent"
                            type="number"
                            min="1"
                            max="10"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <label class="text-sm font-medium"
                        >Calls per day<input
                            v-model.number="form.daily_call_limit"
                            type="number"
                            min="1"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <label class="text-sm font-medium"
                        >Tries per contact<input
                            v-model.number="form.max_attempts"
                            type="number"
                            min="1"
                            max="5"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <label class="text-sm font-medium"
                        >Retry after (minutes)<input
                            v-model.number="form.retry_interval_minutes"
                            type="number"
                            min="15"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <label class="text-sm font-medium"
                        >Longest call (seconds)<input
                            v-model.number="form.max_call_seconds"
                            type="number"
                            min="60"
                            max="1500"
                            :class="field"
                            class="mt-1.5 font-normal"
                    /></label>
                    <div class="text-sm font-medium">
                        Time zone if unknown
                        <SearchableSelect
                            :model-value="form.timezone"
                            :options="timezones"
                            placeholder="Choose a time zone"
                            search-placeholder="Search a city or region"
                            class="z-10! mt-1.5 font-normal"
                            @update:model-value="
                                (zone) => (form.timezone = String(zone))
                            "
                        />
                    </div>
                </div>
            </div>

            <div
                v-if="Object.keys(form.errors).length"
                role="alert"
                class="text-sm text-destructive"
            >
                {{ Object.values(form.errors)[0] }}
            </div>
            <div class="flex justify-end">
                <Button type="submit" size="lg" :disabled="form.processing"
                    ><Megaphone class="size-4" />
                    {{
                        form.processing ? 'Creating…' : 'Create campaign'
                    }}</Button
                >
            </div>
        </form>

        <HeroPanel
            v-if="!campaigns.total && !showForm && ready"
            title="Launch your first campaign"
            text="Pick a caller, choose who to call from your leads, and start."
        >
            <template #actions>
                <Button @click="showForm = true"
                    ><Plus class="size-4" /> New campaign</Button
                >
            </template>
        </HeroPanel>

        <section v-if="campaigns.total">
            <h2 class="mb-3 text-lg font-semibold">Your campaigns</h2>
            <div
                v-if="selectedIds.length"
                class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border bg-card px-4 py-2 text-sm"
            >
                <span>{{ selectedIds.length }} selected</span>
                <div class="flex gap-2">
                    <Button size="sm" variant="ghost" @click="selectedIds = []"
                        >Clear</Button
                    >
                    <Button
                        size="sm"
                        variant="destructive"
                        @click="deleteSelected"
                        ><Trash2 class="size-4" /> Delete selected</Button
                    >
                </div>
            </div>
            <div class="space-y-4">
                <article
                    v-for="c in campaigns.data"
                    :key="c.id"
                    class="relative overflow-hidden rounded-2xl border bg-card p-5 shadow-sm transition hover:shadow-md"
                >
                    <input
                        v-if="deletable(c)"
                        type="checkbox"
                        class="absolute top-4 right-4 z-10 size-4"
                        :checked="selectedIds.includes(c.id)"
                        :aria-label="`Select ${c.name}`"
                        @change="toggleSelected(c.id)"
                    />
                    <div
                        class="pointer-events-none absolute inset-x-0 top-0 h-24 bg-gradient-to-b to-transparent opacity-60"
                        :class="voicePersona(c.agent?.template).glow"
                    />
                    <div class="relative flex flex-wrap items-center gap-3">
                        <img
                            :src="voiceAvatar(c.agent?.template)"
                            alt=""
                            class="size-14 shrink-0 rounded-full object-cover shadow ring-4 ring-card"
                        />
                        <div class="min-w-40 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-base font-semibold">{{
                                    c.name
                                }}</span>
                                <StatusPill
                                    :tone="statusTone(c.status)"
                                    :pulse="c.status === 'running'"
                                    class="capitalize"
                                    >{{ c.status }}</StatusPill
                                >
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ c.agent?.name }} ·
                                {{ objectiveLabel(c.objective) }} ·
                                {{ c.calling_hours_start }}–{{
                                    c.calling_hours_end
                                }}
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-if="c.status === 'draft'"
                                size="sm"
                                @click="act(c, 'start')"
                                ><Play class="size-4" /> Start</Button
                            >
                            <Button
                                v-if="c.status === 'paused'"
                                size="sm"
                                @click="act(c, 'resume')"
                                ><Play class="size-4" /> Resume</Button
                            >
                            <Button
                                v-if="c.status === 'running'"
                                size="sm"
                                variant="outline"
                                @click="act(c, 'pause')"
                                ><Pause class="size-4" /> Pause</Button
                            >
                            <Button
                                v-if="['stopped', 'completed'].includes(c.status)"
                                size="sm"
                                :variant="
                                    needsPeople(c) ? 'outline' : 'default'
                                "
                                @click="restart(c)"
                                ><Play class="size-4" /> Restart</Button
                            >
                            <Button
                                size="sm"
                                :variant="
                                    needsPeople(c) ? 'default' : 'outline'
                                "
                                @click="addPeople(c)"
                            >
                                <UserPlus class="size-4" /> Add people
                            </Button>
                            <Button
                                v-if="canTest(c)"
                                size="sm"
                                variant="outline"
                                @click="testCall(c)"
                            >
                                <PhoneCall class="size-4" /> Test call
                            </Button>
                            <Button
                                v-if="
                                    ['running', 'paused', 'draft'].includes(
                                        c.status,
                                    )
                                "
                                size="sm"
                                variant="ghost"
                                class="text-destructive"
                                @click="act(c, 'stop')"
                                ><Square class="size-4" /> Stop</Button
                            >
                            <Button
                                v-if="deletable(c)"
                                size="sm"
                                variant="ghost"
                                class="text-destructive"
                                @click="deleteCampaign(c)"
                                ><Trash2 class="size-4" /> Delete</Button
                            >
                        </div>
                    </div>

                    <div class="relative mt-4">
                        <div
                            class="mb-1 flex justify-between text-xs text-muted-foreground"
                        >
                            <span>Progress</span>
                            <span>{{ progress(c) }}%</span>
                        </div>
                        <div
                            class="h-2 overflow-hidden rounded-full bg-muted"
                            role="progressbar"
                            :aria-valuenow="progress(c)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <div
                                class="h-full rounded-full bg-gradient-to-r from-blue-500 to-violet-500 transition-all duration-500"
                                :style="{ width: `${progress(c)}%` }"
                            />
                        </div>
                    </div>

                    <div
                        class="relative mt-4 grid grid-cols-3 gap-2 text-center md:grid-cols-6"
                    >
                        <div
                            v-for="t in tiles(c)"
                            :key="t.label"
                            class="rounded-xl bg-muted/60 p-2"
                        >
                            <div class="text-lg font-semibold">
                                {{ t.value }}
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ t.label }}
                            </div>
                        </div>
                    </div>
                </article>
            </div>
            <PageLinks :links="campaigns.links" />
        </section>

        <AddPeopleDialog v-model:open="addOpen" :campaign="addingTo" />
        <RestartCampaignDialog
            v-model:open="restartOpen"
            :campaign="restarting"
            :agents="agents"
            :numbers="numbers"
            @add-people="restarting && addPeople(restarting)"
        />
        <TestCallDialog
            v-model:open="testOpen"
            :agents="agents"
            :numbers="numbers"
            :agent-id="testWith.agentId"
            :number-id="testWith.numberId"
        />
    </div>
</template>
