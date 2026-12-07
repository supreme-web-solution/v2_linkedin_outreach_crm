import { computed, nextTick, ref, watch } from 'vue';
import {
    formatChatDateDivider,
    formatChatMessageTime,
    showChatDateDivider,
} from '@/lib/chatTimeline';
import { formatChatMarkdown } from '@/lib/chatMarkdown';

/** Must stay in sync with AiEmployeeWebController chat validation max. */
export const COMMAND_CENTER_CHAT_MAX_CHARS = 32000;

export type CommandCenterChatMessage = {
    id?: number;
    role: 'user' | 'assistant';
    content: string;
    channel?: string | null;
    progress?: boolean;
    created_at?: string | null;
};

type CommandCenterSettings = {
    enabled: boolean;
    kill_switch: boolean;
    employee_name: string;
};

type ApprovalLite = {
    id: number;
    tool?: string;
    status?: string;
    payload?: Record<string, unknown>;
    card_text?: string;
    funnel?: Array<{
        step: string;
        label: string;
        detail: string;
        status: 'ready' | 'blocked' | 'pending';
    }>;
    actions?: {
        approve_label?: string;
        reject_label?: string;
        preview_label?: string;
        show_preview?: boolean;
        summary?: string;
    };
};

const POLL_MS = 1200;
const POLL_TIMEOUT_MS = 12 * 60 * 1000;
const PENDING_SYNC_MS = 4000;

const DEFAULT_PROCESSING_LABEL = 'Thinking…';

function xsrf(): string {
    return decodeURIComponent(
        document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '',
    );
}

function mergeOlderMessages(
    existing: CommandCenterChatMessage[],
    older: CommandCenterChatMessage[],
): CommandCenterChatMessage[] {
    const seen = new Set(existing.map((m) => m.id).filter(Boolean));
    const prepend = older.filter((m) => !m.id || !seen.has(m.id));

    return [...prepend, ...existing];
}

function mergeNewerMessages(
    existing: CommandCenterChatMessage[],
    newer: CommandCenterChatMessage[],
): CommandCenterChatMessage[] {
    const seen = new Set(existing.map((m) => m.id).filter(Boolean));
    const append = newer.filter((m) => !m.id || !seen.has(m.id));

    if (append.length === 0) {
        return existing;
    }

    return [...existing, ...append];
}

function maxMessageId(messages: CommandCenterChatMessage[]): number {
    let max = 0;
    for (const m of messages) {
        if (typeof m.id === 'number' && m.id > max) {
            max = m.id;
        }
    }
    return max;
}

// Module-level singleton so Inertia navigations do not reset mid-flight polls.
// MUST reset when auth user / org / conversation changes — Soci is per-person.
const chat = ref<CommandCenterChatMessage[]>([]);
const draft = ref('');
const conversationId = ref<number | null>(null);
const boundUserId = ref<number | null>(null);
const boundOrganizationId = ref<number | null>(null);
const settings = ref<CommandCenterSettings>({
    enabled: true,
    kill_switch: false,
    employee_name: 'Soci',
});
const pendingApprovalsCount = ref(0);
const pendingApprovals = ref<ApprovalLite[]>([]);
const sending = ref(false);
const decidingApprovalId = ref<number | null>(null);
const clearingChat = ref(false);
const bootstrapping = ref(false);
const bootstrapped = ref(false);
const hasOlderMessages = ref(false);
const loadingOlder = ref(false);
const preserveScrollOnPrepend = ref(false);
const scrollEl = ref<HTMLElement | null>(null);
const awaitingReply = ref(false);
const processingLabel = ref(DEFAULT_PROCESSING_LABEL);

let pollTimer: ReturnType<typeof setInterval> | null = null;
let pollDeadline = 0;
let pollAfterId = 0;
let pollGeneration = 0;
let pollInFlight = false;
let pendingSyncTimer: ReturnType<typeof setInterval> | null = null;
let pendingSyncInFlight = false;
let pendingSyncSubscribers = 0;

/**
 * Hard-clear the shared Command Center session (logout / account switch).
 * Soci is one employee per user — never leak another account's thread.
 */
export function resetCommandCenterChatSession(): void {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
    if (pendingSyncTimer !== null) {
        clearInterval(pendingSyncTimer);
        pendingSyncTimer = null;
    }
    pollAfterId = 0;
    pollDeadline = 0;
    pollInFlight = false;
    pendingSyncInFlight = false;
    awaitingReply.value = false;
    processingLabel.value = DEFAULT_PROCESSING_LABEL;
    chat.value = [];
    draft.value = '';
    conversationId.value = null;
    boundUserId.value = null;
    boundOrganizationId.value = null;
    pendingApprovals.value = [];
    pendingApprovalsCount.value = 0;
    hasOlderMessages.value = false;
    loadingOlder.value = false;
    bootstrapped.value = false;
    bootstrapping.value = false;
    sending.value = false;
    decidingApprovalId.value = null;
    clearingChat.value = false;
}

function welcomeMessage(name?: string): CommandCenterChatMessage {
    return {
        role: 'assistant',
        content: `Hi — I'm ${name ?? settings.value.employee_name}, your ${document.documentElement.dataset.appName || 'SociFusion'} Command Center.\nTell me what you want to accomplish (same thread as WhatsApp once linked).`,
    };
}

/**
 * Bind this singleton to the authenticated owner. Returns true when the
 * session was wiped because the owner/conversation changed.
 */
function bindOwner(opts: {
    userId?: number | null;
    organizationId?: number | null;
    conversationId?: number | null;
}): boolean {
    const nextUser = opts.userId ?? null;
    const nextOrg = opts.organizationId ?? null;
    const nextConversation = opts.conversationId ?? null;

    const ownerChanged =
        (boundUserId.value !== null && nextUser !== null && boundUserId.value !== nextUser)
        || (boundOrganizationId.value !== null && nextOrg !== null && boundOrganizationId.value !== nextOrg);

    const conversationChanged =
        conversationId.value !== null
        && nextConversation !== null
        && conversationId.value !== nextConversation;

    if (ownerChanged || conversationChanged) {
        resetCommandCenterChatSession();
        if (nextUser !== null) {
            boundUserId.value = nextUser;
        }
        if (nextOrg !== null) {
            boundOrganizationId.value = nextOrg;
        }
        return true;
    }

    if (nextUser !== null) {
        boundUserId.value = nextUser;
    }
    if (nextOrg !== null) {
        boundOrganizationId.value = nextOrg;
    }

    return false;
}

function resetProcessingLabel(): void {
    processingLabel.value = DEFAULT_PROCESSING_LABEL;
}

function clearPollTimer() {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

function stopPolling() {
    clearPollTimer();
    awaitingReply.value = false;
    pollAfterId = 0;
    pollDeadline = 0;
    pollInFlight = false;
    resetProcessingLabel();
}

async function scrollBottom() {
    await nextTick();
    requestAnimationFrame(() => {
        const el = scrollEl.value;
        if (el) {
            el.scrollTop = el.scrollHeight;
        }
    });
}

function applyApprovals(data: {
    pending_approvals?: ApprovalLite[];
    pending_approvals_count?: number;
}) {
    if (Array.isArray(data.pending_approvals)) {
        pendingApprovals.value = data.pending_approvals;
        pendingApprovalsCount.value = data.pending_approvals.length;
    } else if (typeof data.pending_approvals_count === 'number') {
        pendingApprovalsCount.value = data.pending_approvals_count;
    }
}

/**
 * Light refresh so WhatsApp Launch/Reject clears the web CTA without a full chat reload.
 */
async function refreshPendingApprovals(): Promise<void> {
    if (pendingSyncInFlight || bootstrapping.value) {
        return;
    }

    pendingSyncInFlight = true;
    try {
        if (conversationId.value) {
            const maxId = maxMessageId(chat.value);
            const params = new URLSearchParams({
                conversation_id: String(conversationId.value),
                after_id: String(Math.max(0, maxId)),
            });
            const res = await fetch(`/ai-employee/messages?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
                credentials: 'same-origin',
            });
            const data = await res.json();
            if (res.ok) {
                applyApprovals(data);
                return;
            }
        }

        const res = await fetch('/ai-employee/widget/bootstrap', {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (res.ok) {
            applyApprovals(data);
            if (data.conversation_id && !conversationId.value) {
                conversationId.value = data.conversation_id;
            }
        }
    } catch {
        // ignore transient sync errors
    } finally {
        pendingSyncInFlight = false;
    }
}

function startPendingSync(): void {
    pendingSyncSubscribers += 1;
    if (pendingSyncTimer !== null) {
        return;
    }
    void refreshPendingApprovals();
    pendingSyncTimer = setInterval(() => {
        void refreshPendingApprovals();
    }, PENDING_SYNC_MS);
}

function stopPendingSync(): void {
    pendingSyncSubscribers = Math.max(0, pendingSyncSubscribers - 1);
    if (pendingSyncSubscribers > 0) {
        return;
    }
    if (pendingSyncTimer !== null) {
        clearInterval(pendingSyncTimer);
        pendingSyncTimer = null;
    }
}

async function pollOnce(generation: number): Promise<boolean> {
    if (generation !== pollGeneration) {
        return false;
    }
    if (!conversationId.value || pollAfterId <= 0 || pollInFlight) {
        return false;
    }

    pollInFlight = true;

    try {
        const params = new URLSearchParams({
            conversation_id: String(conversationId.value),
            after_id: String(pollAfterId),
        });

        const res = await fetch(`/ai-employee/messages?${params.toString()}`, {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            credentials: 'same-origin',
        });
        const data = await res.json();

        if (generation !== pollGeneration) {
            return false;
        }

        if (!res.ok) {
            return false;
        }

        const newer = Array.isArray(data.messages) ? (data.messages as CommandCenterChatMessage[]) : [];
        applyApprovals(data);

        const processing = data.processing as { active?: boolean; label?: string } | null | undefined;
        if (processing?.active && typeof processing.label === 'string' && processing.label.trim() !== '') {
            processingLabel.value = processing.label.trim();
        }

        if (newer.length) {
            chat.value = mergeNewerMessages(chat.value, newer);
            await scrollBottom();
        }

        const finalAssistant = newer.find((m) => {
            if (m.role !== 'assistant' || typeof m.content !== 'string') {
                return false;
            }
            if (m.progress) {
                return false;
            }
            const text = m.content.trim();
            return text !== '' && !/^\.{1,3}$|^…$/.test(text);
        });

        const processingActive = Boolean(processing?.active);

        if (finalAssistant && !processingActive) {
            clearPollTimer();
            awaitingReply.value = false;
            pollAfterId = 0;
            pollDeadline = 0;
            sending.value = false;
            return true;
        }

        if (processingActive) {
            awaitingReply.value = true;
            sending.value = true;
        }

        return false;
    } catch {
        return false;
    } finally {
        if (generation === pollGeneration) {
            pollInFlight = false;
        }
    }
}

function startPolling(afterMessageId: number) {
    clearPollTimer();
    pollGeneration += 1;
    const generation = pollGeneration;

    pollAfterId = afterMessageId;
    pollDeadline = Date.now() + POLL_TIMEOUT_MS;
    awaitingReply.value = true;
    sending.value = true;
    pollInFlight = false;
    resetProcessingLabel();

    void pollOnce(generation);

    pollTimer = setInterval(() => {
        if (generation !== pollGeneration) {
            clearPollTimer();
            return;
        }

        if (Date.now() > pollDeadline) {
            stopPolling();
            sending.value = false;
            chat.value = [
                ...chat.value,
                {
                    role: 'assistant',
                    content:
                        'This is taking longer than expected. Soci may still be working in the background — wait a moment, then refresh the page. If nothing appears, send your message again and make sure the queue worker is running.',
                    channel: 'web',
                    created_at: new Date().toISOString(),
                },
            ];
            void scrollBottom();
            return;
        }

        void pollOnce(generation);
    }, POLL_MS);
}

function resumePendingTurn(pending: {
    after_message_id?: number;
    processing?: { label?: string };
} | null | undefined): void {
    const afterId = Number(pending?.after_message_id ?? 0);
    if (afterId <= 0) {
        return;
    }

    const label = pending?.processing?.label;
    if (typeof label === 'string' && label.trim() !== '') {
        processingLabel.value = label.trim();
    } else {
        resetProcessingLabel();
    }

    startPolling(afterId);
}

async function bootstrap(force = false) {
    if (bootstrapping.value || (bootstrapped.value && !force)) {
        return;
    }

    bootstrapping.value = true;

    try {
        const res = await fetch('/ai-employee/widget/bootstrap', {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok) return;

        const wiped = bindOwner({
            userId: data.owner_user_id ?? null,
            organizationId: data.owner_organization_id ?? null,
            conversationId: data.conversation_id ?? null,
        });

        conversationId.value = data.conversation_id ?? null;
        settings.value = {
            enabled: Boolean(data.settings?.enabled),
            kill_switch: Boolean(data.settings?.kill_switch),
            employee_name: data.settings?.employee_name ?? 'Soci',
        };
        pendingApprovalsCount.value = Number(data.pending_approvals_count ?? 0);
        if (Array.isArray(data.pending_approvals)) {
            pendingApprovals.value = data.pending_approvals;
            pendingApprovalsCount.value = data.pending_approvals.length;
        }
        hasOlderMessages.value = Boolean(data.has_older_messages);

        const messages = Array.isArray(data.messages) ? data.messages : [];
        if (wiped || !awaitingReply.value) {
            chat.value = messages.length ? [...messages] : [welcomeMessage()];
        } else if (messages.length) {
            // Keep typing state; still merge any newer server rows (e.g. the reply).
            chat.value = mergeNewerMessages(chat.value, messages);
        }

        bootstrapped.value = true;

        if (data.pending_turn?.after_message_id && !awaitingReply.value) {
            resumePendingTurn(data.pending_turn);
        }

        await scrollBottom();
    } finally {
        bootstrapping.value = false;
    }
}

/**
 * Hydrate from full Command Center Inertia props (shared with widget singleton).
 * Same conversation: never clobber a live mid-flight poll.
 * Different user / org / conversation: hard replace — Soci is per account.
 */
function hydrateFromPage(payload: {
    conversation_id: number;
    messages: CommandCenterChatMessage[];
    has_older_messages?: boolean;
    pending_approvals?: ApprovalLite[];
    pending_turn?: { after_message_id?: number; processing?: { label?: string } } | null;
    settings?: Partial<CommandCenterSettings> & { autonomy_level?: number };
    owner_user_id?: number | null;
    owner_organization_id?: number | null;
}) {
    const wiped = bindOwner({
        userId: payload.owner_user_id,
        organizationId: payload.owner_organization_id,
        conversationId: payload.conversation_id,
    });

    conversationId.value = payload.conversation_id;

    const incoming = Array.isArray(payload.messages) ? payload.messages : [];
    const localMax = maxMessageId(chat.value);
    const incomingMax = maxMessageId(incoming);

    if (wiped || !awaitingReply.value) {
        if (wiped || incomingMax >= localMax || chat.value.length === 0) {
            chat.value = incoming.length
                ? [...incoming]
                : [welcomeMessage(payload.settings?.employee_name)];
        } else if (incoming.length) {
            // Same owner, same conversation, local has newer optimistic rows — keep them.
            chat.value = mergeNewerMessages(incoming, chat.value);
        }
    } else if (incoming.length) {
        chat.value = mergeNewerMessages(chat.value, incoming);
    }

    hasOlderMessages.value = Boolean(payload.has_older_messages);
    if (Array.isArray(payload.pending_approvals)) {
        pendingApprovals.value = payload.pending_approvals;
        pendingApprovalsCount.value = payload.pending_approvals.length;
    }
    if (payload.settings) {
        settings.value = {
            enabled: Boolean(payload.settings.enabled ?? settings.value.enabled),
            kill_switch: Boolean(payload.settings.kill_switch ?? settings.value.kill_switch),
            employee_name: payload.settings.employee_name ?? settings.value.employee_name,
        };
    }
    bootstrapped.value = true;

    if (payload.pending_turn?.after_message_id && !awaitingReply.value) {
        resumePendingTurn(payload.pending_turn);
    }
}

async function loadOlderMessages() {
    if (loadingOlder.value || !hasOlderMessages.value || !conversationId.value) return;

    const oldestId = chat.value.find((m) => m.id)?.id;
    if (!oldestId) return;

    loadingOlder.value = true;
    preserveScrollOnPrepend.value = true;
    const el = scrollEl.value;
    const prevHeight = el?.scrollHeight ?? 0;
    const prevTop = el?.scrollTop ?? 0;

    try {
        const params = new URLSearchParams({
            conversation_id: String(conversationId.value),
            before_id: String(oldestId),
        });
        const res = await fetch(`/ai-employee/messages?${params.toString()}`, {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok) return;

        chat.value = mergeOlderMessages(chat.value, data.messages ?? []);
        hasOlderMessages.value = Boolean(data.has_older);

        await nextTick();
        if (el) {
            el.scrollTop = prevTop + (el.scrollHeight - prevHeight);
        }
    } finally {
        loadingOlder.value = false;
        preserveScrollOnPrepend.value = false;
    }
}

function onChatScroll() {
    const el = scrollEl.value;
    if (!el || loadingOlder.value || !hasOlderMessages.value) return;

    if (el.scrollTop < 96) {
        void loadOlderMessages();
    }
}

async function send(textOverride?: string) {
    const text = (textOverride ?? draft.value).trim();
    if (!text || sending.value || awaitingReply.value) return;
    if (text.length > COMMAND_CENTER_CHAT_MAX_CHARS) return;

    if (!conversationId.value) {
        await bootstrap(true);
    }
    if (!conversationId.value) return;

    sending.value = true;
    chat.value = [
        ...chat.value,
        {
            role: 'user',
            content: text,
            channel: 'web',
            created_at: new Date().toISOString(),
        },
    ];
    if (!textOverride) draft.value = '';
    await scrollBottom();

    try {
        const res = await fetch('/ai-employee/chat', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({
                message: text,
                conversation_id: conversationId.value,
            }),
            credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({} as Record<string, unknown>));
        if (!res.ok && res.status !== 202) {
            const validation =
                data?.errors && typeof data.errors === 'object'
                    ? Object.values(data.errors as Record<string, string[]>)
                          .flat()
                          .filter(Boolean)
                          .join(' ')
                    : '';
            throw new Error(
                validation ||
                    (typeof data.message === 'string' ? data.message : '') ||
                    `Request failed (${res.status})`,
            );
        }

        conversationId.value = data.conversation_id ?? conversationId.value;

        if (data.user_message?.id) {
            for (let i = chat.value.length - 1; i >= 0; i -= 1) {
                const row = chat.value[i];
                if (row?.role === 'user' && !row.id) {
                    chat.value[i] = {
                        ...row,
                        id: Number(data.user_message.id),
                        created_at: data.user_message.created_at ?? row.created_at,
                    };
                    chat.value = [...chat.value];
                    break;
                }
            }
        }

        applyApprovals(data);

        const queued =
            res.status === 202 ||
            data.status === 'queued' ||
            data.pending === true;
        const afterId = Number(data.after_message_id ?? data.user_message?.id ?? 0);

        if (queued && afterId > 0) {
            startPolling(afterId);
            return;
        }

        const reply = typeof data.reply === 'string' ? data.reply.trim() : '';
        // Never surface empty / placeholder replies from a sync response.
        if (reply !== '' && !/^\.{1,3}$|^…$/.test(reply)) {
            chat.value = [
                ...chat.value,
                {
                    role: 'assistant',
                    content: reply,
                    channel: 'web',
                    created_at: new Date().toISOString(),
                },
            ];
        }

        sending.value = false;
        awaitingReply.value = false;
        await scrollBottom();
    } catch (err) {
        stopPolling();
        sending.value = false;
        const detail = err instanceof Error ? err.message.trim() : '';
        const looksLikeValidation =
            /must not be greater than|may not be greater than|too long|characters/i.test(detail);
        chat.value = [
            ...chat.value,
            {
                role: 'assistant',
                content: looksLikeValidation
                    ? detail || 'That message is too long for chat. Paste a shorter ICP summary, or split it into sections.'
                    : detail && !/failed to fetch|networkerror/i.test(detail)
                      ? detail
                      : 'Something went wrong. Check AI provider config and try again.',
                channel: 'web',
                created_at: new Date().toISOString(),
            },
        ];
        await scrollBottom();
    }
}

watch(
    () => chat.value.length,
    (next, prev) => {
        if (preserveScrollOnPrepend.value || next <= prev) return;
        void scrollBottom();
    },
);

watch([sending, awaitingReply], ([isSending, isAwaiting]) => {
    if (isSending || isAwaiting) {
        void scrollBottom();
    }
});

function formatMessageHtml(content: string) {
    return formatChatMarkdown(content);
}

function approvalApproveLabel(approval: ApprovalLite): string {
    return approval.actions?.approve_label || 'Launch';
}

function approvalRejectLabel(approval: ApprovalLite): string {
    return approval.actions?.reject_label || 'Reject';
}

function approvalSummary(approval: ApprovalLite): string {
    return approval.actions?.summary || 'Action ready to confirm';
}

async function decideApproval(approvalId: number, decision: 'approve' | 'reject', draftText?: string) {
    if (decidingApprovalId.value !== null || sending.value || awaitingReply.value) {
        return;
    }

    decidingApprovalId.value = approvalId;

    try {
        const res = await fetch('/ai-employee/approvals/decide', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({
                approval_id: approvalId,
                decision,
                draft_text: draftText,
            }),
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.message ?? 'Decision failed');
        }

        applyApprovals(data);

        if (typeof data.reply === 'string' && data.reply.trim() !== '') {
            chat.value = [
                ...chat.value,
                {
                    role: 'assistant',
                    content: data.reply,
                    channel: 'web',
                    created_at: new Date().toISOString(),
                },
            ];
            await scrollBottom();
        }
    } catch {
        chat.value = [
            ...chat.value,
            {
                role: 'assistant',
                content: 'Could not complete that action. Open Command Center and try again.',
                channel: 'web',
                created_at: new Date().toISOString(),
            },
        ];
        await scrollBottom();
    } finally {
        decidingApprovalId.value = null;
    }
}

async function clearChat(): Promise<boolean> {
    if (clearingChat.value || sending.value || awaitingReply.value) {
        return false;
    }

    const confirmed = window.confirm(
        'Clear chat and start a fresh thread?\n\n'
            + 'This archives the current conversation (web + WhatsApp share it). '
            + 'Pending Launch items stay in Review & Launch. Old messages are kept in the archive, not deleted.',
    );

    if (!confirmed) {
        return false;
    }

    clearingChat.value = true;
    stopPolling();

    try {
        const res = await fetch('/ai-employee/chat/clear', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.message ?? 'Could not clear chat');
        }

        conversationId.value = data.conversation_id ?? null;
        hasOlderMessages.value = Boolean(data.has_older_messages);
        applyApprovals(data);

        const messages = Array.isArray(data.messages) ? data.messages : [];
        chat.value = messages.length
            ? [...messages]
            : [
                  {
                      role: 'assistant',
                      content: `Hi — I'm ${settings.value.employee_name}, your ${document.documentElement.dataset.appName || 'SociFusion'} Command Center.\nFresh thread started.`,
                  },
              ];

        draft.value = '';
        bootstrapped.value = true;
        await scrollBottom();
        return true;
    } catch {
        chat.value = [
            ...chat.value,
            {
                role: 'assistant',
                content: 'Could not clear the chat. Try again in a moment.',
                channel: 'web',
                created_at: new Date().toISOString(),
            },
        ];
        await scrollBottom();
        return false;
    } finally {
        clearingChat.value = false;
        sending.value = false;
        awaitingReply.value = false;
    }
}

/**
 * Shared Command Center chat API (widget + full page).
 * Always returns the same module-level refs so navigations stay non-blocking.
 */
export function useCommandCenterChat() {
    const draftOverLimit = computed(
        () => draft.value.length > COMMAND_CENTER_CHAT_MAX_CHARS,
    );
    const draftCharCount = computed(() => draft.value.length);
    const canSendDraft = computed(() => {
        const text = draft.value.trim();
        return text !== '' && text.length <= COMMAND_CENTER_CHAT_MAX_CHARS;
    });

    return {
        chat,
        draft,
        draftOverLimit,
        draftCharCount,
        canSendDraft,
        maxChatChars: COMMAND_CENTER_CHAT_MAX_CHARS,
        conversationId,
        settings,
        pendingApprovalsCount,
        pendingApprovals,
        sending,
        awaitingReply,
        processingLabel,
        decidingApprovalId,
        clearingChat,
        bootstrapping,
        bootstrapped,
        hasOlderMessages,
        loadingOlder,
        scrollEl,
        bootstrap,
        hydrateFromPage,
        send,
        clearChat,
        decideApproval,
        approvalApproveLabel,
        approvalRejectLabel,
        approvalSummary,
        loadOlderMessages,
        onChatScroll,
        scrollBottom,
        stopPolling,
        startPendingSync,
        stopPendingSync,
        refreshPendingApprovals,
        formatMessageHtml,
        formatChatDateDivider,
        formatChatMessageTime,
        showChatDateDivider,
    };
}
