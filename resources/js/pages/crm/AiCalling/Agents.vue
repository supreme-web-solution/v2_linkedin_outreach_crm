<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AgentForm from '@/components/ai-calling/AgentForm.vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import PageLinks from '@/components/ai-calling/PageLinks.vue';
import StatusPill from '@/components/ai-calling/StatusPill.vue';
import TestCallDialog from '@/components/ai-calling/TestCallDialog.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import EmptyState from '@/components/ui/EmptyState.vue';
import { agentSettings } from '@/lib/voiceAgentForm';
import type {
    SavedAgentSettings,
    VoiceChoice,
    VoiceTemplate,
} from '@/lib/voiceAgentForm';
import {
    voiceAvatar as avatar,
    voicePersona as persona,
} from '@/lib/voiceAgents';
import {
    Bot,
    Mic,
    Pencil,
    PhoneCall,
    Plus,
    ShieldCheck,
    Trash2,
    Upload,
    X,
} from '@lucide/vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Voice Agents', href: '/ai-calling/agents' },
        ],
    },
});

type Agent = SavedAgentSettings & {
    id: number;
    name: string;
    business_name: string;
    template: string;
    status: string;
    version: number;
    voice_id: string | null;
    unpublished_changes: boolean;
    /** Campaigns that still need this agent. */
    campaigns: { id: number; name: string }[];
};

const props = defineProps<{
    agents: {
        data: Agent[];
        total: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    /** Every published agent, whichever page it is on. */
    published: { id: number; name: string; template?: string }[];
    templates: Record<string, VoiceTemplate>;
    voices: VoiceChoice[];
    default_voice_sample: string | null;
    numbers: { id: number; e164: string; label: string | null }[];
}>();

const roleName = (key: string) =>
    (props.templates[key]?.label ?? '').replace(/^AI /, '');
const voiceName = (id: string | null) =>
    !id
        ? 'Default voice'
        : (props.voices.find((v) => v.id === id)?.name ?? 'Chosen voice');

const showForm = ref(props.agents.total === 0);
const form = useForm(agentSettings(props.templates));

function submit() {
    form.post('/ai-calling/agents', {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
            form.reset('name', 'business_name');
        },
    });
}

const publishing = ref<number | null>(null);

function publish(id: number) {
    router.post(
        `/ai-calling/agents/${id}/publish`,
        {},
        {
            preserveScroll: true,
            onStart: () => (publishing.value = id),
            onFinish: () => (publishing.value = null),
        },
    );
}

const editing = ref<Agent | null>(null);
const editForm = useForm(agentSettings(props.templates));
// Separate from the agent, so the window keeps its contents while it closes.
const editorOpen = ref(false);

function edit(a: Agent) {
    editForm.defaults(agentSettings(props.templates, a));
    editForm.reset();
    editForm.clearErrors();
    editing.value = a;
    editorOpen.value = true;
}

function closeEditor() {
    if (editForm.processing) {
        return;
    }

    if (editForm.isDirty && !confirm('Discard your changes?')) {
        return;
    }

    editorOpen.value = false;
}

function save(thenPublish: boolean) {
    const id = editing.value?.id;

    if (!id) {
        return;
    }

    editForm.put(`/ai-calling/agents/${id}`, {
        preserveScroll: true,
        onSuccess: () => {
            editorOpen.value = false;

            if (thenPublish) {
                publish(id);
            }
        },
    });
}

const deleting = ref<Agent | null>(null);
const deleteOpen = ref(false);
const removing = ref(false);

function askToDelete(a: Agent) {
    deleting.value = a;
    deleteOpen.value = true;
}

function remove() {
    if (!deleting.value) {
        return;
    }

    router.delete(`/ai-calling/agents/${deleting.value.id}`, {
        preserveScroll: true,
        onStart: () => (removing.value = true),
        onFinish: () => {
            removing.value = false;
            deleteOpen.value = false;
        },
    });
}

const testOpen = ref(false);
const testAgent = ref<number>();

function testCall(id: number) {
    testAgent.value = id;
    testOpen.value = true;
}

const status = (a: Agent) => {
    if (a.status !== 'published') {
        return { tone: 'amber', label: 'Draft · publish to use it' } as const;
    }

    return a.unpublished_changes
        ? ({ tone: 'amber', label: 'Changes not published yet' } as const)
        : ({ tone: 'green', label: `Live · version ${a.version}` } as const);
};
const needsPublish = (a: Agent) =>
    a.status !== 'published' || a.unpublished_changes;
</script>

<template>
    <Head title="Voice Agents" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-2xl font-semibold">
                <Bot class="size-6" /> Voice Agents
            </h1>
            <Button
                v-if="agents.total"
                :variant="showForm ? 'outline' : 'default'"
                @click="showForm = !showForm"
            >
                <component :is="showForm ? X : Plus" class="size-4" />
                {{ showForm ? 'Close' : 'New agent' }}
            </Button>
        </div>
        <AiCallingTabs />

        <form v-if="showForm" class="mb-8 space-y-6" @submit.prevent="submit">
            <AgentForm
                v-model:form="form"
                :templates="templates"
                :voices="voices"
                :default-voice-sample="default_voice_sample"
            />
            <div
                class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between"
            >
                <p
                    class="flex items-center gap-2 text-xs text-muted-foreground"
                >
                    <ShieldCheck class="size-4 shrink-0 text-emerald-600" />
                    Stops when asked, never invents prices, never claims to be
                    human.
                </p>
                <Button type="submit" size="lg" :disabled="form.processing">
                    <Mic class="size-4" />
                    {{ form.processing ? 'Creating…' : 'Create agent' }}
                </Button>
            </div>
        </form>

        <EmptyState
            v-if="!agents.total && !showForm"
            :icon="Bot"
            title="Create your first voice agent"
            description="Pick a caller, name it and publish."
        >
            <Button @click="showForm = true"
                ><Plus class="mr-2 size-4" /> New agent</Button
            >
        </EmptyState>

        <section v-if="agents.total">
            <h2 class="mb-3 text-lg font-semibold">Your agents</h2>
            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                <article
                    v-for="a in agents.data"
                    :key="a.id"
                    class="relative flex flex-col overflow-hidden rounded-2xl border bg-card p-4 shadow-sm transition hover:shadow-lg"
                >
                    <div
                        class="pointer-events-none absolute inset-x-0 top-0 h-20 bg-gradient-to-b to-transparent"
                        :class="persona(a.template).glow"
                    />
                    <div class="relative flex items-center gap-3">
                        <img
                            :src="avatar(a.template)"
                            alt=""
                            class="size-14 shrink-0 rounded-full object-cover shadow ring-4 ring-card"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold">
                                {{ a.name }}
                            </div>
                            <div class="truncate text-xs text-muted-foreground">
                                {{ roleName(a.template) }} ·
                                {{ a.business_name }}
                            </div>
                            <div class="truncate text-xs text-muted-foreground">
                                {{ voiceName(a.voice_id) }}
                            </div>
                        </div>
                        <Button
                            variant="ghost"
                            size="icon"
                            class="shrink-0 self-start text-muted-foreground hover:bg-destructive/10 hover:text-destructive"
                            :aria-label="`Delete ${a.name}`"
                            title="Delete agent"
                            @click="askToDelete(a)"
                        >
                            <Trash2 class="size-4" />
                        </Button>
                    </div>
                    <div class="relative mt-4">
                        <StatusPill
                            :tone="status(a).tone"
                            :pulse="status(a).tone === 'green'"
                            >{{ status(a).label }}</StatusPill
                        >
                    </div>
                    <div class="relative mt-3 grid grid-cols-2 gap-2">
                        <Button size="sm" variant="outline" @click="edit(a)">
                            <Pencil class="size-4" /> Edit
                        </Button>
                        <Button
                            size="sm"
                            :variant="needsPublish(a) ? 'default' : 'outline'"
                            :disabled="publishing !== null"
                            @click="publish(a.id)"
                        >
                            <Upload class="size-4" />
                            {{
                                publishing === a.id
                                    ? 'Publishing…'
                                    : a.status === 'published' &&
                                        !a.unpublished_changes
                                      ? 'Republish'
                                      : 'Publish'
                            }}
                        </Button>
                        <Button
                            v-if="a.status === 'published'"
                            size="sm"
                            class="col-span-2"
                            :variant="needsPublish(a) ? 'outline' : 'default'"
                            @click="testCall(a.id)"
                        >
                            <PhoneCall class="size-4" /> Test call
                        </Button>
                    </div>
                </article>
            </div>
            <PageLinks :links="agents.links" />
        </section>

        <TestCallDialog
            v-model:open="testOpen"
            :agents="published"
            :numbers="numbers"
            :agent-id="testAgent"
        />

        <Dialog
            :open="editorOpen"
            @update:open="(open) => !open && closeEditor()"
        >
            <DialogContent
                class="flex max-h-[90vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl"
            >
                <div class="border-b p-5 pr-12">
                    <DialogTitle>Edit {{ editing?.name }}</DialogTitle>
                    <DialogDescription class="mt-1.5">
                        {{
                            editing?.status === 'published'
                                ? 'Calls keep using the published version until you publish your changes.'
                                : 'Publish when you are ready to use this agent in a campaign.'
                        }}
                    </DialogDescription>
                </div>
                <form class="flex min-h-0 flex-col" @submit.prevent>
                    <div class="min-h-0 overflow-y-auto bg-muted/30 p-5">
                        <AgentForm
                            v-model:form="editForm"
                            compact
                            :templates="templates"
                            :voices="voices"
                            :default-voice-sample="default_voice_sample"
                        />
                    </div>
                    <div
                        class="flex flex-wrap items-center justify-end gap-2 border-t p-4"
                    >
                        <Button
                            type="button"
                            variant="ghost"
                            class="mr-auto"
                            @click="closeEditor"
                            >Cancel</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="editForm.processing"
                            @click="save(false)"
                            >Save only</Button
                        >
                        <Button
                            type="button"
                            :disabled="editForm.processing"
                            @click="save(true)"
                        >
                            <Upload class="size-4" />
                            {{
                                editForm.processing
                                    ? 'Saving…'
                                    : 'Save and publish'
                            }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="deleteOpen"
            @update:open="(open) => !removing && (deleteOpen = open)"
        >
            <DialogContent>
                <template v-if="deleting">
                    <div class="flex items-center gap-3 pr-8">
                        <img
                            :src="avatar(deleting.template)"
                            alt=""
                            class="size-12 shrink-0 rounded-full object-cover"
                        />
                        <DialogTitle class="min-w-0 break-words">
                            {{
                                deleting.campaigns.length
                                    ? `${deleting.name} is still in use`
                                    : `Delete ${deleting.name}?`
                            }}
                        </DialogTitle>
                    </div>
                    <DialogDescription v-if="deleting.campaigns.length">
                        Stop
                        {{
                            deleting.campaigns
                                .map((c) => `“${c.name}”`)
                                .join(', ')
                        }}
                        on the Campaigns tab first, then delete this agent.
                    </DialogDescription>
                    <DialogDescription v-else>
                        You will not be able to use it again. Its past calls
                        stay in your history.
                    </DialogDescription>
                    <div class="flex flex-wrap justify-end gap-2">
                        <Button
                            variant="outline"
                            :disabled="removing"
                            @click="deleteOpen = false"
                            >Cancel</Button
                        >
                        <Button v-if="deleting.campaigns.length" as-child>
                            <Link href="/ai-calling/campaigns"
                                >Go to campaigns</Link
                            >
                        </Button>
                        <Button
                            v-else
                            variant="destructive"
                            :disabled="removing"
                            @click="remove"
                        >
                            <Trash2 class="size-4" />
                            {{ removing ? 'Deleting…' : 'Delete agent' }}
                        </Button>
                    </div>
                </template>
            </DialogContent>
        </Dialog>
    </div>
</template>
