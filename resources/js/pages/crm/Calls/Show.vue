<script setup lang="ts">
import AppSelect from '@/components/ui/AppSelect.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Bell, Calendar, CheckCircle2, Copy, Info, Loader2, MessageSquare, Send, Sparkles, Video, X, XCircle } from '@lucide/vue';
import AppToolbarButton from '@/components/crm/AppToolbarButton.vue';
import LinkedInPageHeading from '@/components/crm/LinkedInPageHeading.vue';
import { Switch } from '@/components/ui/switch';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { computed, nextTick, onMounted, ref, watch } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Call Manager', href: '/calls' },
            { title: 'Detail' },
        ],
    },
});

const props = defineProps<{
    call: {
        id: number;
        prospect_name: string | null;
        prospect_headline: string | null;
        connection_id: string | null;
        conversation_id: number | null;
        status: string;
        pipeline_stage: string;
        pending_message: string | null;
        scheduled_send_at: string | null;
        scheduled_call_at: string | null;
        has_conversation: boolean;
        launch_pending?: boolean;
        launch_error_user?: string | null;
        calendar_html_link?: string | null;
        meeting_url?: string | null;
        calendar_sync_error?: boolean;
        requested_call_at?: string | null;
        ready_to_send: boolean;
        reminders: Array<{ id: number; message: string; send_at: string; status: string }>;
    };
    messages: Array<{ id: number; direction: string; body: string; at: string | null }>;
    latestAnalysis: Record<string, unknown> | null;
    settings: { calendar_url: string };
    bookingUrl?: string | null;
    hasUnipile: boolean;
    hasCalendarIntegration?: boolean;
    aiConfigured: boolean;
    auto_send_suggestions: boolean;
    auto_send_overridden?: boolean;
    suggestedConversations: Array<{
        id: number;
        prospect_name: string | null;
        prospect_headline: string | null;
        provider_chat_id: string | null;
        last_message_at: string | null;
    }>;
}>();

function conversationLabel(c: (typeof props.suggestedConversations)[0]) {
    const name = c.prospect_name?.trim() || 'Unknown contact';
    const headline = c.prospect_headline?.trim();
    const date = c.last_message_at?.slice(0, 10);
    if (headline) return `${name} · ${headline}`;
    if (date) return `${name} · ${date}`;
    return name;
}

const linkForm = useForm({
    conversation_id: props.call.conversation_id ? String(props.call.conversation_id) : '',
});

const showLinkExisting = ref(false);

function linkConversation() {
    if (!linkForm.conversation_id) return;
    linkForm.post(`/calls/${props.call.id}/link-conversation`, { preserveScroll: true });
}

const sending = ref(false);
const analyzing = ref(false);
const messageScroll = ref<HTMLElement | null>(null);

/** A saved time as this computer's clock shows it, in the form a date and time box takes. */
function toLocalInput(at: string | null) {
    if (!at) {
        return '';
    }

    const d = new Date(at);

    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}

/** A time the calendar turned down stays in the box, ready to be saved again. */
const boxTime = computed(() =>
    props.call.status !== 'booked' && props.call.requested_call_at ? props.call.requested_call_at : props.call.scheduled_call_at,
);

const editForm = useForm({
    pending_message: props.call.pending_message ?? '',
    scheduled_call_at: toLocalInput(boxTime.value),
    prospect_name: props.call.prospect_name ?? '',
});

const autoSendEnabled = ref(props.auto_send_suggestions);
const autoSendSaving = ref(false);

watch(
    () => props.auto_send_suggestions,
    (value) => {
        autoSendEnabled.value = value;
    },
);

function toggleAutoSend(enabled: boolean) {
    autoSendEnabled.value = enabled;
    autoSendSaving.value = true;
    router.put(`/calls/${props.call.id}`, { auto_send_suggestions: enabled }, {
        preserveScroll: true,
        onFinish: () => {
            autoSendSaving.value = false;
        },
    });
}

const canSend = computed(() => {
    if (!editForm.pending_message?.trim() || !props.hasUnipile || sending.value || props.call.launch_pending) {
        return false;
    }
    if (props.call.has_conversation) {
        return true;
    }
    return Boolean(props.call.connection_id);
});

const sendButtonTitle = computed(() =>
    props.call.has_conversation ? 'Send message' : 'Start chat & send opening message',
);

const messageHasCalendarPlaceholder = computed(() => editForm.pending_message?.includes('{calendar_url}') ?? false);

function insertBookingLink() {
    if (!props.bookingUrl) return;
    const text = editForm.pending_message?.trim() ?? '';
    if (text.includes('{calendar_url}')) {
        editForm.pending_message = text.replaceAll('{calendar_url}', props.bookingUrl);
        return;
    }
    if (text.includes(props.bookingUrl)) return;
    editForm.pending_message = text ? `${text}\n\n${props.bookingUrl}` : props.bookingUrl;
}

async function copyBookingLink() {
    if (!props.bookingUrl) return;
    try {
        await navigator.clipboard.writeText(props.bookingUrl);
    } catch {
        // ignore
    }
}

const aiSource = computed(() => (props.latestAnalysis?.source as string | undefined) ?? null);

const aiAutoSendTooltip = computed(() => {
    const mode = autoSendEnabled.value
        ? 'AI replies send automatically when this prospect messages you.'
        : 'AI drafts appear in the composer for you to review before sending.';
    const scope = props.auto_send_overridden
        ? 'This override applies to this chat only.'
        : 'Uses your flow default — toggle to override for this chat only.';

    return `${mode} ${scope}`;
});

const intentLabel = computed(() => {
    const intent = props.latestAnalysis?.current_intent as string | undefined;
    if (!intent || intent === 'unknown') return null;
    return intent.replace(/_/g, ' ');
});

watch(
    () => props.call.pending_message,
    (value) => {
        editForm.pending_message = value ?? '';
    },
);

watch(boxTime, (value) => {
    editForm.scheduled_call_at = toLocalInput(value);
});

function scrollToBottom() {
    nextTick(() => {
        const el = messageScroll.value;
        if (el) {
            el.scrollTop = el.scrollHeight;
        }
    });
}

onMounted(scrollToBottom);
watch(() => props.messages.length, scrollToBottom);

function formatTime(at: string | null) {
    if (!at) return '';
    try {
        return new Date(at).toLocaleString(undefined, {
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return at.slice(0, 16);
    }
}

function sendNow() {
    if (!canSend.value) return;
    sending.value = true;
    router.post(`/calls/${props.call.id}/send`, { pending_message: editForm.pending_message }, {
        preserveScroll: true,
        onFinish: () => { sending.value = false; },
    });
}

function runAnalyze() {
    analyzing.value = true;
    router.post(`/calls/${props.call.id}/analyze`, {}, {
        preserveScroll: true,
        onFinish: () => { analyzing.value = false; },
    });
}

function dismissSuggestion() {
    editForm.pending_message = '';
    router.post(`/calls/${props.call.id}/dismiss`, {}, { preserveScroll: true });
}

function saveEdits() {
    // Sent with its zone, so the server does not read this computer's time as its own.
    editForm
        .transform((data) => ({
            ...data,
            scheduled_call_at: data.scheduled_call_at ? new Date(data.scheduled_call_at).toISOString() : '',
        }))
        .put(`/calls/${props.call.id}`, { preserveScroll: true });
}

function setStatus(status: string) {
    router.put(`/calls/${props.call.id}`, { status }, { preserveScroll: true });
}

function onComposerKeydown(e: KeyboardEvent) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendNow();
    }
}

const stageLabel: Record<string, string> = {
    engaged: 'Engaged',
    scheduling: 'Scheduling',
    booked: 'Booked',
    completed: 'Completed',
    lost: 'Lost',
};
</script>

<template>
    <Head :title="call.prospect_name ?? 'Call detail'" />

    <div class="flex h-[calc(100dvh-7rem)] min-h-[32rem] flex-col gap-3 overflow-hidden p-4">
        <p v-if="call.launch_error_user" class="shrink-0 rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-800 dark:text-red-200">
            {{ call.launch_error_user }}
        </p>

        <div class="flex shrink-0 flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 flex-col gap-1">
                <Link href="/calls" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                    <ArrowLeft class="h-4 w-4" /> Back to pipeline
                </Link>
                <div class="flex flex-wrap items-center gap-2">
                    <LinkedInPageHeading
                        inline
                        :icon-size="24"
                        heading-class="truncate text-xl font-semibold"
                        :title="call.prospect_name || call.connection_id || `Call #${call.id}`"
                    >
                        <template #trailing>
                            <span class="rounded-full border px-2 py-0.5 text-xs font-medium capitalize">
                                {{ stageLabel[call.pipeline_stage] ?? call.status }}
                            </span>
                        </template>
                    </LinkedInPageHeading>
                </div>
                <p v-if="call.prospect_headline" class="truncate text-sm text-muted-foreground">{{ call.prospect_headline }}</p>
            </div>
            <div class="flex shrink-0 flex-wrap gap-2">
                <AppToolbarButton variant="success" @click="setStatus('completed')">
                    <CheckCircle2 class="h-4 w-4" /> Mark completed
                </AppToolbarButton>
                <AppToolbarButton variant="dangerGradient" @click="setStatus('lost')">
                    <XCircle class="h-4 w-4" /> Mark lost
                </AppToolbarButton>
            </div>
        </div>

        <div class="grid min-h-0 flex-1 gap-4 lg:grid-cols-5">
            <!-- Chat column -->
            <div class="flex min-h-0 flex-col overflow-hidden rounded-xl border border-border bg-card shadow-sm lg:col-span-3">
                <div class="shrink-0 border-b border-border px-4 py-2.5">
                    <h2 class="text-sm font-semibold">LinkedIn conversation</h2>
                    <p v-if="!call.has_conversation" class="mt-0.5 text-xs text-amber-700 dark:text-amber-300">
                        Edit your opening message below, then send to start the chat.
                    </p>
                </div>

                <!-- Scrollable messages -->
                <div ref="messageScroll" class="min-h-0 flex-1 overflow-y-auto bg-muted/20 px-4 py-6">
                    <div v-if="!messages.length" class="flex h-full min-h-[14rem] items-center justify-center p-4">
                        <div
                            v-if="!call.has_conversation"
                            class="flex max-w-sm flex-col items-center gap-3 rounded-2xl border border-dashed border-primary/25 bg-card/80 px-6 py-8 text-center shadow-sm"
                        >
                            <div class="flex h-14 w-14 items-center justify-center rounded-full bg-primary/10 text-primary">
                                <Loader2 v-if="call.launch_pending" class="h-7 w-7 animate-spin" />
                                <MessageSquare v-else class="h-7 w-7" />
                            </div>
                            <div class="space-y-1">
                                <p class="text-base font-semibold text-foreground">
                                    {{ call.launch_pending ? 'Sending your message…' : 'No messages yet' }}
                                </p>
                                <p class="text-sm text-muted-foreground">
                                    <template v-if="call.launch_pending">
                                        Hang tight — your opening message is being sent via LinkedIn.
                                    </template>
                                    <template v-else>
                                        Edit your opening message below, then tap send to start this LinkedIn chat.
                                    </template>
                                </p>
                            </div>
                            <ol v-if="!call.launch_pending" class="mt-1 space-y-1.5 text-left text-xs text-muted-foreground">
                                <li class="flex items-start gap-2">
                                    <span class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[10px] font-semibold text-primary">1</span>
                                    <span>Review or edit the message in the box below</span>
                                </li>
                                <li class="flex items-start gap-2">
                                    <span class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[10px] font-semibold text-primary">2</span>
                                    <span>Click the send button to start the chat</span>
                                </li>
                            </ol>
                        </div>
                        <div
                            v-else
                            class="border border-border bg-card shadow-sm flex max-w-sm flex-col items-center gap-3 rounded-2xl px-6 py-8 text-center"
                        >
                            <div class="flex h-14 w-14 items-center justify-center rounded-full bg-muted text-muted-foreground">
                                <MessageSquare class="h-7 w-7" />
                            </div>
                            <div class="space-y-1">
                                <p class="text-base font-semibold text-foreground">No messages yet</p>
                                <p class="text-sm text-muted-foreground">
                                    Chat is live — send a follow-up below or wait for a reply.
                                </p>
                            </div>
                        </div>
                    </div>
                    <div v-else class="flex flex-col gap-2">
                        <div
                            v-for="m in messages"
                            :key="m.id"
                            class="flex"
                            :class="m.direction === 'inbound' ? 'justify-start' : 'justify-end'"
                        >
                            <div
                                class="max-w-[min(85%,28rem)] rounded-2xl px-3 py-2 text-sm shadow-sm"
                                :class="m.direction === 'inbound'
                                    ? 'rounded-bl-md bg-card text-foreground ring-1 ring-border'
                                    : 'rounded-br-md bg-gradient-to-b from-blue-500 to-blue-600 text-primary-foreground'"
                            >
                                <p class="whitespace-pre-wrap break-words">{{ m.body }}</p>
                                <p
                                    class="mt-1 text-[10px]"
                                    :class="m.direction === 'inbound' ? 'text-muted-foreground' : 'text-primary-foreground/70'"
                                >
                                    {{ formatTime(m.at) }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- WhatsApp-style composer -->
                <div class="shrink-0 border-t border-border bg-card p-3">
                    <div
                        v-if="latestAnalysis?.next_action || intentLabel"
                        class="mb-2 flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                    >
                        <span v-if="latestAnalysis?.next_action" class="rounded-md bg-violet-100 px-2 py-0.5 text-violet-800 dark:bg-violet-900/40 dark:text-violet-200">
                            {{ latestAnalysis.next_action }}
                        </span>
                        <span v-if="intentLabel">Intent: {{ intentLabel }}</span>
                        <span v-if="aiSource === 'heuristic' && aiConfigured" class="text-amber-600 dark:text-amber-400">
                            OpenAI unavailable — using built-in rules
                        </span>
                        <span v-else-if="aiSource === 'heuristic'">Built-in suggestion</span>
                        <button
                            v-if="editForm.pending_message"
                            type="button"
                            class="ml-auto text-muted-foreground hover:text-foreground"
                            @click="dismissSuggestion"
                        >
                            <X class="inline h-3 w-3" /> Clear
                        </button>
                    </div>

                    <div class="flex items-end gap-2">
                        <button
                            type="button"
                            title="Generate AI suggestion"
                            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-violet-200 bg-violet-50 text-violet-700 hover:bg-violet-100 disabled:opacity-50 dark:border-violet-800 dark:bg-violet-950/40 dark:text-violet-300"
                            :disabled="analyzing || !call.has_conversation"
                            @click="runAnalyze"
                        >
                            <Loader2 v-if="analyzing" class="h-4 w-4 animate-spin" />
                            <Sparkles v-else class="h-4 w-4" />
                        </button>

                        <textarea
                            v-model="editForm.pending_message"
                            rows="3"
                            class="composer-input max-h-36 min-h-[4.5rem] flex-1 resize-none overflow-y-auto rounded-2xl border-2 border-primary/20 bg-muted/40 px-4 py-3 text-sm leading-relaxed text-foreground shadow-sm placeholder:text-muted-foreground focus:border-primary/40 focus:bg-background focus:outline-none focus:ring-2 focus:ring-primary/25"
                            :placeholder="call.has_conversation ? 'Type a message or tap ✨ for an AI suggestion…' : 'Edit your opening message…'"
                            @keydown="onComposerKeydown"
                        />

                        <button
                            type="button"
                            :title="sendButtonTitle"
                            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-gradient-to-b from-blue-500 to-blue-600 text-white shadow-sm shadow-blue-950/20 ring-1 ring-inset ring-white/15 hover:from-blue-500 hover:to-blue-700 active:from-blue-600 active:to-blue-700 disabled:opacity-40"
                            :disabled="!canSend"
                            @click="sendNow"
                        >
                            <Loader2 v-if="sending" class="h-4 w-4 animate-spin" />
                            <Send v-else class="h-4 w-4" />
                        </button>
                    </div>

                    <p v-if="!hasUnipile" class="mt-2 text-xs text-yellow-600">
                        Connect LinkedIn under <Link href="/integrations" class="underline">Integrations</Link> to send messages.
                    </p>
                    <p v-else-if="!call.has_conversation" class="mt-2 text-xs text-muted-foreground">
                        Send starts the LinkedIn chat with your edited opening message. Add <code>{calendar_url}</code> if you want their personal booking link inserted when sent.
                    </p>
                    <p v-if="messageHasCalendarPlaceholder && bookingUrl" class="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                        Preview with link:
                        <button type="button" class="font-medium text-primary underline" @click="insertBookingLink">Replace {calendar_url}</button>
                    </p>
                    <p v-else class="mt-1 text-[10px] text-muted-foreground">
                        Enter to send · Shift+Enter for new line
                    </p>

                    <div v-if="!call.has_conversation && suggestedConversations.length" class="mt-3 border-t border-border pt-3">
                        <button
                            type="button"
                            class="text-xs font-medium text-muted-foreground hover:text-foreground"
                            @click="showLinkExisting = !showLinkExisting"
                        >
                            {{ showLinkExisting ? 'Hide' : 'Already chatted on LinkedIn?' }} — link existing thread
                        </button>
                        <form v-if="showLinkExisting" class="mt-2 flex flex-wrap items-end gap-2" @submit.prevent="linkConversation">
                            <label class="grid min-w-[200px] flex-1 gap-1 text-sm">
                                <span class="text-xs text-muted-foreground">Matching threads for this prospect</span>
                                <AppSelect v-model="linkForm.conversation_id" class="rounded-lg border border-border bg-background px-3 py-2 text-sm">
                                    <option value="">Select a thread…</option>
                                    <option v-for="c in suggestedConversations" :key="c.id" :value="String(c.id)">
                                        {{ conversationLabel(c) }}
                                    </option>
                                </AppSelect>
                            </label>
                            <button
                                type="submit"
                                class="rounded-lg border border-border px-3 py-2 text-sm font-medium hover:bg-muted/50"
                                :disabled="!linkForm.conversation_id || linkForm.processing"
                            >
                                Link thread
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Sidebar: AI + booking + reminders -->
            <div class="flex min-h-0 flex-col gap-2 overflow-y-auto lg:col-span-2 lg:overflow-hidden">
                <div class="flex shrink-0 items-center justify-between gap-2 rounded-xl border border-border bg-card px-3 py-2 shadow-sm">
                    <div class="flex min-w-0 items-center gap-1.5">
                        <Sparkles class="h-3.5 w-3.5 shrink-0 text-violet-600" />
                        <span class="text-sm font-medium">Auto-send AI</span>
                        <Tooltip :delay-duration="200">
                            <TooltipTrigger as-child>
                                <button
                                    type="button"
                                    class="rounded p-0.5 text-muted-foreground hover:text-foreground"
                                    aria-label="About AI auto-send"
                                >
                                    <Info class="h-3.5 w-3.5" />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent side="left" align="start" class="max-w-[14rem] text-xs leading-relaxed">
                                {{ aiAutoSendTooltip }}
                            </TooltipContent>
                        </Tooltip>
                    </div>
                    <Switch
                        :model-value="autoSendEnabled"
                        :disabled="autoSendSaving"
                        class="shrink-0"
                        @update:model-value="toggleAutoSend"
                    />
                </div>

                <div class="shrink-0 rounded-xl border border-border bg-card shadow-sm">
                    <div class="flex items-center justify-between border-b border-border px-3 py-2">
                        <div class="flex items-center gap-2">
                            <Calendar class="h-4 w-4" />
                            <h2 class="text-sm font-semibold">Book call</h2>
                        </div>
                        <Tooltip :delay-duration="200">
                            <TooltipTrigger as-child>
                                <button
                                    type="button"
                                    class="rounded-md p-1 text-muted-foreground hover:bg-muted/60 hover:text-foreground"
                                    aria-label="How booking works"
                                >
                                    <Info class="h-4 w-4" />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent side="left" align="start" class="max-w-[16rem] text-xs leading-relaxed">
                                When a prospect agrees to a call — from your calendar link or in chat — pick the date here.
                                We’ll move them to <strong class="text-foreground">Booked</strong> and queue reminder messages before the call.
                                <template v-if="hasCalendarIntegration">
                                    A Google Calendar or Outlook event is created automatically when you save.
                                </template>
                            </TooltipContent>
                        </Tooltip>
                    </div>
                    <form class="space-y-2 p-2.5" @submit.prevent="saveEdits">
                        <div v-if="call.meeting_url" class="rounded-lg border border-primary/30 bg-primary/5 px-2 py-1.5">
                            <a
                                :href="call.meeting_url"
                                target="_blank"
                                rel="noopener"
                                class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-primary px-2.5 py-1.5 text-sm font-medium text-primary-foreground hover:bg-primary/90"
                            >
                                <Video class="h-3.5 w-3.5" />
                                Join meeting
                            </a>
                            <a
                                v-if="call.calendar_html_link"
                                :href="call.calendar_html_link"
                                target="_blank"
                                rel="noopener"
                                class="mt-1 block truncate text-center text-[11px] text-primary underline"
                            >
                                Open in calendar
                            </a>
                        </div>
                        <div v-else-if="call.calendar_html_link" class="rounded-lg border border-green-200 bg-green-50 px-2 py-1.5 text-xs dark:border-green-900/40 dark:bg-green-950/30">
                            <a :href="call.calendar_html_link" target="_blank" rel="noopener" class="block truncate font-medium text-green-700 underline dark:text-green-300">Open in calendar</a>
                        </div>
                        <p v-else-if="call.calendar_sync_error" class="rounded-lg border border-red-200 bg-red-50 px-2 py-1.5 text-[11px] text-red-800 dark:border-red-900/40 dark:bg-red-950/30 dark:text-red-200">
                            <template v-if="call.status === 'booked'">Your calendar could not be updated. The call is still booked.</template>
                            <template v-else-if="call.requested_call_at">Not booked. Your calendar did not accept {{ formatTime(call.requested_call_at) }}. Confirm the time, then save it here.</template>
                            <template v-else>Your calendar could not be updated.</template>
                        </p>
                        <div class="grid gap-2">
                            <label class="grid gap-0.5 text-sm">
                                <span class="text-[11px] font-medium text-muted-foreground">Prospect name</span>
                                <input v-model="editForm.prospect_name" type="text" class="rounded-lg border border-border bg-background px-2 py-1.5 text-sm" />
                            </label>
                            <label class="grid gap-0.5 text-sm">
                                <span class="text-[11px] font-medium text-muted-foreground">Call date &amp; time</span>
                                <input v-model="editForm.scheduled_call_at" type="datetime-local" class="rounded-lg border border-border bg-background px-2 py-1.5 text-sm" />
                            </label>
                        </div>
                        <div v-if="bookingUrl" class="flex items-center gap-2 rounded-lg border border-dashed border-primary/25 bg-primary/5 px-2 py-1.5 text-[11px]">
                            <span class="shrink-0 font-medium text-primary">Booking link</span>
                            <a :href="bookingUrl" target="_blank" rel="noopener" class="min-w-0 flex-1 truncate text-primary underline">{{ bookingUrl }}</a>
                            <button type="button" class="shrink-0 rounded p-0.5 hover:bg-primary/10" title="Copy link" @click="copyBookingLink">
                                <Copy class="h-3.5 w-3.5 text-primary" />
                            </button>
                        </div>
                        <div v-else-if="settings.calendar_url" class="rounded-lg border border-dashed border-primary/25 bg-primary/5 px-2 py-1.5 text-[11px]">
                            <a :href="settings.calendar_url" target="_blank" rel="noopener" class="block truncate text-primary underline">{{ settings.calendar_url }}</a>
                        </div>
                        <p v-else class="text-[11px] text-muted-foreground">
                            <Link href="/calls" class="text-primary underline">Call settings</Link> to add a calendar link.
                        </p>
                        <button
                            type="submit"
                            class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-gradient-to-b from-blue-500 to-blue-600 px-2.5 py-1.5 text-sm font-medium text-primary-foreground shadow-sm disabled:opacity-50"
                            :disabled="editForm.processing || !editForm.scheduled_call_at"
                        >
                            <Calendar class="h-3.5 w-3.5" />
                            Save &amp; schedule
                        </button>
                    </form>
                </div>

                <div v-if="call.reminders.length" class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                    <div class="flex shrink-0 items-center justify-between border-b border-border px-3 py-2">
                        <div class="flex items-center gap-2">
                            <Bell class="h-4 w-4" />
                            <h2 class="text-sm font-semibold">Reminders</h2>
                        </div>
                        <span class="text-xs text-muted-foreground">{{ call.reminders.length }}</span>
                    </div>
                    <ul class="min-h-0 flex-1 divide-y divide-border overflow-y-auto">
                        <li v-for="r in call.reminders" :key="r.id" class="px-3 py-1.5 text-sm">
                            <p class="line-clamp-2">{{ r.message }}</p>
                            <p class="text-xs text-muted-foreground">{{ formatTime(r.send_at) }} · {{ r.status }}</p>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.composer-input {
    scrollbar-width: none;
    -ms-overflow-style: none;
}

.composer-input::-webkit-scrollbar {
    display: none;
}
</style>
