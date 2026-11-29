<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { jsonRequest } from '@/lib/jsonRequest';
import { voiceAvatar } from '@/lib/voiceAgents';
import { History, PhoneCall, PhoneOff, RotateCcw } from '@lucide/vue';

interface TestCall {
    id: number;
    agent_id: number | null;
    to: string;
    age_seconds: number;
    status: string;
    outcome: string | null;
    duration_seconds: number | null;
    summary: string | null;
    transcript: string | null;
    complete: boolean;
}

const props = defineProps<{
    /** Published agents only. */
    agents: { id: number; name: string; template?: string }[];
    numbers: { id: number; e164: string; label: string | null }[];
    agentId?: number;
    numberId?: number;
}>();
const open = defineModel<boolean>('open', { required: true });

const REMEMBERED = 'ai-calling.test-number';
/** A call cannot be ended in its first moments. */
const HOLD_SECONDS = 10;
const agent = ref<number | string>('');
const from = ref<number | string>('');
const to = ref('');
const yourName = ref('');
const confirmed = ref(false);
const error = ref('');
const placing = ref(false);
const ending = ref(false);
const call = ref<TestCall | null>(null);
const calledNumber = ref('');

const chosen = computed(() =>
    props.agents.find((a) => a.id === Number(agent.value)),
);
const ready = computed(
    () => props.agents.length > 0 && props.numbers.length > 0,
);

let timer: ReturnType<typeof setTimeout> | undefined;
let polls = 0;

let round = 0;

function stopPolling() {
    clearTimeout(timer);
    timer = undefined;
    // An answer already on its way is out of date now.
    round++;
}

/** Seconds left before End call may be pressed. */
const wait = ref(0);
let ticker: ReturnType<typeof setInterval> | undefined;

function stopCountdown() {
    clearInterval(ticker);
    ticker = undefined;
}

function countdown(seconds: number) {
    stopCountdown();
    wait.value = Math.max(0, Math.ceil(seconds));

    if (wait.value) {
        ticker = setInterval(() => {
            if (--wait.value <= 0) {
                stopCountdown();
            }
        }, 1000);
    }
}

function poll(id: number) {
    stopPolling();
    const asked = round;
    timer = setTimeout(async () => {
        const res = await jsonRequest<TestCall>(`/ai-calling/test-calls/${id}`);

        // The window moved on while we were asking.
        if (asked !== round || !open.value || call.value?.id !== id) {
            return;
        }

        if (res.ok) {
            call.value = res.data;

            // It is over, so a failed hang-up no longer matters.
            if (!live.value) {
                error.value = '';
            }
        }

        // About eight minutes or more: longer than a test call can run.
        if (!call.value.complete && ++polls < 160) {
            poll(id);
        }
    }, 3000);
}

/** Put a call on screen and keep asking about it until there is nothing more to hear. */
function follow(next: TestCall) {
    stopPolling();

    if (call.value?.id !== next.id) {
        countdown(HOLD_SECONDS - next.age_seconds);
    }

    call.value = next;
    polls = 0;

    if (!next.complete) {
        poll(next.id);
    }
}

/** A call still going (the window was closed on it) comes back, so it can be ended. */
async function resume() {
    const res = await jsonRequest<{ call: TestCall | null }>(
        '/ai-calling/test-calls/active',
    );
    const active = res.ok ? res.data.call : null;

    if (!active || !open.value || call.value) {
        return;
    }

    agent.value = active.agent_id ?? agent.value;
    calledNumber.value = active.to;
    error.value = '';
    follow(active);
}

async function end() {
    const id = call.value?.id;

    if (!id || ending.value) {
        return;
    }

    error.value = '';
    ending.value = true;
    const res = await jsonRequest<TestCall>(
        `/ai-calling/test-calls/${id}/end`,
        {},
    );
    ending.value = false;

    // The window moved on while we were asking.
    if (call.value?.id !== id) {
        return;
    }

    if (res.ok) {
        follow(res.data);
    } else {
        error.value = res.message;
    }
}

watch(open, (isOpen) => {
    stopPolling();
    stopCountdown();

    if (!isOpen) {
        return;
    }

    agent.value =
        props.agents.find((a) => a.id === props.agentId)?.id ??
        props.agents[0]?.id ??
        '';
    from.value =
        props.numbers.find((n) => n.id === props.numberId)?.id ??
        props.numbers[0]?.id ??
        '';
    confirmed.value = false;
    error.value = '';
    ending.value = false;
    call.value = null;
    resume();

    try {
        to.value = localStorage.getItem(REMEMBERED) ?? '';
    } catch {
        // Not remembered in this browser.
    }
});

onBeforeUnmount(() => {
    stopPolling();
    stopCountdown();
});

async function place() {
    if (placing.value) {
        return;
    }

    error.value = '';
    placing.value = true;
    const res = await jsonRequest<TestCall>('/ai-calling/test-calls', {
        agent_id: Number(agent.value),
        phone_number_id: Number(from.value),
        to: to.value,
        name: yourName.value,
        confirmed: confirmed.value,
    });
    placing.value = false;

    if (!res.ok) {
        error.value = res.message;
        // Refused because a call is already going: show that one.
        await resume();

        return;
    }

    try {
        localStorage.setItem(REMEMBERED, to.value);
    } catch {
        // Not remembered in this browser.
    }

    calledNumber.value = to.value;
    follow(res.data);
}

function again() {
    stopPolling();
    error.value = '';
    call.value = null;
}

const progress = computed(() => {
    const c = call.value;

    if (!c) {
        return '';
    }

    if (c.status === 'ongoing') {
        return 'On the call…';
    }

    if (c.status === 'ended') {
        return c.complete
            ? 'Call finished'
            : 'Call ended. Writing the summary…';
    }

    if (c.status === 'failed' || c.status === 'skipped') {
        return 'The call did not go through';
    }

    return 'Ringing your phone…';
});
const live = computed(() =>
    ['queued', 'dialing', 'ongoing'].includes(call.value?.status ?? ''),
);
// Only an answered call can be ended from here.
const answered = computed(() => call.value?.status === 'ongoing');
const words = (value: string) =>
    value.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
const length = (seconds: number) =>
    seconds < 60
        ? `${seconds}s`
        : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;

const field =
    'h-10 w-full rounded-lg border bg-background px-3 text-sm outline-none transition focus:border-primary focus:ring-2 focus:ring-primary/20';
</script>

<template>
    <Dialog :open="open" @update:open="(value) => (open = value)">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-md">
            <div class="flex items-center gap-3 pr-8">
                <img
                    :src="voiceAvatar(chosen?.template)"
                    alt=""
                    class="size-12 shrink-0 rounded-full object-cover shadow"
                />
                <div class="min-w-0">
                    <DialogTitle>Test call</DialogTitle>
                    <DialogDescription class="mt-1">
                        Hear the agent on your own phone first.
                    </DialogDescription>
                </div>
            </div>

            <template v-if="!ready">
                <p class="text-sm text-muted-foreground">
                    {{
                        agents.length
                            ? 'Add a phone number to call from first.'
                            : 'Publish a voice agent first.'
                    }}
                </p>
                <div class="flex justify-end">
                    <Button as-child>
                        <Link
                            :href="
                                agents.length
                                    ? '/ai-calling'
                                    : '/ai-calling/agents'
                            "
                            >{{
                                agents.length ? 'Go to setup' : 'Voice agents'
                            }}</Link
                        >
                    </Button>
                </div>
            </template>

            <form
                v-else-if="!call"
                class="space-y-3"
                novalidate
                @submit.prevent="place"
            >
                <div v-if="agents.length > 1" class="text-sm font-medium">
                    Voice agent
                    <AppSelect
                        v-model="agent"
                        aria-label="Voice agent"
                        :class="field"
                        class="mt-1.5 font-normal"
                    >
                        <option v-for="a in agents" :key="a.id" :value="a.id">
                            {{ a.name }}
                        </option>
                    </AppSelect>
                </div>
                <div v-if="numbers.length > 1" class="text-sm font-medium">
                    Calls from
                    <AppSelect
                        v-model="from"
                        aria-label="Calls from"
                        :class="field"
                        class="mt-1.5 font-normal"
                    >
                        <option v-for="n in numbers" :key="n.id" :value="n.id">
                            {{ n.e164 }}{{ n.label ? ' · ' + n.label : '' }}
                        </option>
                    </AppSelect>
                </div>
                <label class="block text-sm font-medium">
                    Your phone number
                    <input
                        v-model="to"
                        type="tel"
                        inputmode="tel"
                        autocomplete="tel"
                        placeholder="+1 415 555 0100"
                        :class="field"
                        class="mt-1.5 font-normal"
                    />
                    <span
                        class="mt-1 block text-xs font-normal text-muted-foreground"
                        >Start with + and your country code.</span
                    >
                </label>
                <label class="block text-sm font-medium">
                    Your first name
                    <span class="font-normal text-muted-foreground"
                        >(optional)</span
                    >
                    <input
                        v-model="yourName"
                        maxlength="80"
                        autocomplete="given-name"
                        :class="field"
                        class="mt-1.5 font-normal"
                    />
                </label>
                <label class="flex items-start gap-2.5 text-sm">
                    <input
                        v-model="confirmed"
                        type="checkbox"
                        class="mt-0.5 size-4 shrink-0 accent-primary"
                    />
                    This is my number, or its owner expects this call.
                </label>
                <p v-if="error" role="alert" class="text-sm text-destructive">
                    {{ error }}
                </p>
                <Button
                    type="submit"
                    size="lg"
                    class="w-full"
                    :disabled="placing || !to.trim() || !confirmed"
                >
                    <PhoneCall class="size-4" />
                    {{ placing ? 'Calling…' : 'Call me now' }}
                </Button>
                <p class="text-center text-xs text-muted-foreground">
                    Uses credits like any call and is saved in Call History.
                </p>
            </form>

            <div v-else class="space-y-4">
                <div
                    class="flex flex-col items-center gap-2 py-3 text-center"
                    role="status"
                >
                    <span class="relative flex size-14">
                        <span
                            v-if="live"
                            class="absolute inset-0 animate-ping rounded-full bg-primary/30"
                        />
                        <span
                            class="relative flex size-14 items-center justify-center rounded-full bg-primary text-primary-foreground"
                            ><PhoneCall class="size-6"
                        /></span>
                    </span>
                    <div class="text-base font-semibold">{{ progress }}</div>
                    <div class="text-sm text-muted-foreground">
                        {{ calledNumber }}
                        <template v-if="call.duration_seconds">
                            · {{ length(call.duration_seconds) }}</template
                        >
                        <template v-if="call.outcome">
                            · {{ words(call.outcome) }}</template
                        >
                    </div>
                </div>
                <p
                    v-if="call.summary"
                    class="rounded-xl bg-muted/60 p-3 text-sm"
                >
                    {{ call.summary }}
                </p>
                <details v-if="call.transcript" class="rounded-xl border">
                    <summary
                        class="cursor-pointer p-3 text-sm font-medium text-primary"
                    >
                        What was said
                    </summary>
                    <p
                        class="max-h-48 overflow-y-auto px-3 pb-3 text-sm whitespace-pre-wrap"
                    >
                        {{ call.transcript }}
                    </p>
                </details>
                <p v-if="error" role="alert" class="text-sm text-destructive">
                    {{ error }}
                </p>
                <div v-if="live" class="space-y-2">
                    <Button
                        variant="destructive"
                        size="lg"
                        class="w-full tabular-nums"
                        :disabled="ending || wait > 0 || !answered"
                        @click="end"
                    >
                        <PhoneOff class="size-4" />
                        {{
                            ending
                                ? 'Ending…'
                                : wait > 0
                                  ? `End call in ${wait}s`
                                  : 'End call'
                        }}
                    </Button>
                    <p
                        v-if="!answered"
                        class="text-center text-xs text-muted-foreground"
                    >
                        Works once you answer. To stop it now, decline on your
                        phone.
                    </p>
                </div>
                <div class="flex flex-wrap justify-end gap-2">
                    <Button v-if="!live" variant="outline" @click="again">
                        <RotateCcw class="size-4" /> Call again
                    </Button>
                    <Button as-child :variant="live ? 'ghost' : 'default'">
                        <Link href="/ai-calling/history"
                            ><History class="size-4" /> Call history</Link
                        >
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
