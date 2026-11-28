<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Bot, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Voice Agents', href: '/ai-calling/agents' },
        ],
    },
});

interface Agent {
    id: number;
    name: string;
    business_name: string;
    template: string;
    status: string;
    version: number;
    voice_id: string | null;
    language: string;
    personality: string;
}
interface Template {
    label: string;
    description: string;
    objective: string;
    opening_line: string;
    questions: string[];
}
interface Voice {
    id: string;
    name: string;
    provider: string;
    gender: string;
    accent: string | null;
}

const props = defineProps<{ agents: Agent[]; templates: Record<string, Template>; voices: Voice[] }>();

const showForm = ref(props.agents.length === 0);
const form = useForm({
    template: 'lead_qualifier',
    name: '',
    business_name: '',
    voice_id: '',
    language: 'en-US',
    personality: 'professional',
    speaking_speed: 'normal',
    objective: '',
    opening_line: '',
    knowledge: { company: '', services: '', pricing: '', target_customers: '', hours: '', booking: '', faqs: '', objections: '' } as Record<string, string>,
    qualification_questions: [] as string[],
    restrictions: '',
    transfer_number: '',
});

const tpl = computed(() => props.templates[form.template]);
const knowledgeFields: [string, string, string][] = [
    ['company', 'About your business', 'What you do, who you serve.'],
    ['services', 'Products and services', 'What you offer.'],
    ['pricing', 'Pricing (optional)', 'The agent only quotes what you write here.'],
    ['faqs', 'Common questions', 'Q and A the agent may answer.'],
    ['objections', 'Common objections', 'How to respond, e.g. "We already have an agency".'],
    ['booking', 'Booking and next step', 'e.g. "Book a 20 minute call with our consultants."'],
];

function pickTemplate(key: string) {
    form.template = key;
    form.qualification_questions = [...props.templates[key].questions];
}
pickTemplate('lead_qualifier');

function submit() {
    form.post('/ai-calling/agents', { preserveScroll: true, onSuccess: () => { showForm.value = false; form.reset('name', 'business_name'); } });
}
function publish(a: Agent) {
    router.post(`/ai-calling/agents/${a.id}/publish`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Voice Agents" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex items-center justify-between">
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><Bot class="size-6" /> Voice Agents</h1>
            <Button @click="showForm = !showForm"><Plus class="mr-2 size-4" /> New agent</Button>
        </div>
        <AiCallingTabs />

        <form v-if="showForm" class="mb-8 space-y-6 rounded-lg border bg-card p-5" @submit.prevent="submit">
            <div>
                <div class="mb-2 text-sm font-medium">1. Choose a template</div>
                <div class="grid gap-3 md:grid-cols-3">
                    <button
                        v-for="(t, key) in templates"
                        :key="key"
                        type="button"
                        class="rounded-lg border p-3 text-left transition-colors"
                        :class="form.template === key ? 'border-primary bg-primary/5' : 'hover:bg-muted'"
                        @click="pickTemplate(String(key))"
                    >
                        <div class="text-sm font-medium">{{ t.label }}</div>
                        <div class="mt-1 text-xs text-muted-foreground">{{ t.description }}</div>
                    </button>
                </div>
            </div>

            <div>
                <div class="mb-2 text-sm font-medium">2. Identity and voice</div>
                <div class="grid gap-3 md:grid-cols-2">
                    <input v-model="form.name" placeholder="Agent name, e.g. Sarah" class="h-9 rounded-md border bg-background px-3 text-sm" required />
                    <input v-model="form.business_name" placeholder="Business it represents" class="h-9 rounded-md border bg-background px-3 text-sm" required />
                    <AppSelect v-model="form.voice_id" class="h-9 rounded-md border bg-background px-3 text-sm">
                        <option value="">Default voice</option>
                        <option v-for="v in voices" :key="v.id" :value="v.id">{{ v.name }} ({{ v.gender }}{{ v.accent ? ', ' + v.accent : '' }})</option>
                    </AppSelect>
                    <AppSelect v-model="form.personality" class="h-9 rounded-md border bg-background px-3 text-sm">
                        <option value="professional">Professional</option>
                        <option value="friendly">Friendly</option>
                        <option value="consultative">Consultative</option>
                        <option value="energetic">Energetic</option>
                    </AppSelect>
                    <AppSelect v-model="form.speaking_speed" class="h-9 rounded-md border bg-background px-3 text-sm">
                        <option value="slow">Slow</option>
                        <option value="normal">Normal speed</option>
                        <option value="fast">Fast</option>
                    </AppSelect>
                    <input v-model="form.transfer_number" placeholder="Human transfer number, e.g. +441234567890 (optional)" class="h-9 rounded-md border bg-background px-3 text-sm" />
                </div>
            </div>

            <div>
                <div class="mb-2 text-sm font-medium">3. What should it say and ask</div>
                <textarea v-model="form.opening_line" rows="2" class="mb-3 w-full rounded-md border bg-background p-3 text-sm" :placeholder="tpl.opening_line" />
                <textarea v-model="form.objective" rows="2" class="mb-3 w-full rounded-md border bg-background p-3 text-sm" :placeholder="tpl.objective" />
                <div class="space-y-2">
                    <input
                        v-for="(_, i) in form.qualification_questions"
                        :key="i"
                        v-model="form.qualification_questions[i]"
                        class="h-9 w-full rounded-md border bg-background px-3 text-sm"
                    />
                    <button type="button" class="text-xs text-primary" @click="form.qualification_questions.push('')">+ Add question</button>
                </div>
            </div>

            <div>
                <div class="mb-2 text-sm font-medium">4. Business knowledge</div>
                <div class="grid gap-3 md:grid-cols-2">
                    <label v-for="[key, label, hint] in knowledgeFields" :key="key" class="block">
                        <span class="text-xs font-medium">{{ label }}</span>
                        <textarea v-model="form.knowledge[key]" rows="3" :placeholder="hint" class="mt-1 w-full rounded-md border bg-background p-2 text-sm" />
                    </label>
                </div>
                <label class="mt-3 block">
                    <span class="text-xs font-medium">Never say or promise</span>
                    <textarea v-model="form.restrictions" rows="2" placeholder="e.g. Never guarantee results or discuss competitors." class="mt-1 w-full rounded-md border bg-background p-2 text-sm" />
                </label>
            </div>

            <div v-if="Object.keys(form.errors).length" class="text-sm text-destructive">{{ Object.values(form.errors)[0] }}</div>
            <p class="text-xs text-muted-foreground">
                The agent always introduces itself as an AI assistant, respects "stop calling" immediately, and never invents prices or confirms bookings it cannot verify.
            </p>
            <Button type="submit" :disabled="form.processing">Create agent</Button>
        </form>

        <EmptyState v-if="!agents.length && !showForm" :icon="Bot" title="Create your first voice agent" description="Pick a template, add a few facts about your business and publish. Your agent is ready to call in minutes.">
            <Button @click="showForm = true"><Plus class="mr-2 size-4" /> New agent</Button>
        </EmptyState>

        <div class="grid gap-3 md:grid-cols-2">
            <div v-for="a in agents" :key="a.id" class="rounded-lg border bg-card p-4">
                <div class="flex items-start justify-between">
                    <div>
                        <div class="font-medium">{{ a.name }}</div>
                        <div class="text-xs text-muted-foreground">{{ a.business_name }} · {{ templates[a.template]?.label }}</div>
                    </div>
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="a.status === 'published' ? 'bg-green-100 text-green-700' : 'bg-muted text-muted-foreground'">
                        {{ a.status === 'published' ? `v${a.version} live` : 'draft' }}
                    </span>
                </div>
                <div class="mt-3">
                    <Button size="sm" :variant="a.status === 'published' ? 'outline' : 'default'" @click="publish(a)">
                        {{ a.status === 'published' ? 'Republish' : 'Publish' }}
                    </Button>
                </div>
            </div>
        </div>
    </div>
</template>
