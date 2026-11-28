<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Megaphone, Pause, Play, Plus, Square, Upload } from '@lucide/vue';
import { ref } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import { Button } from '@/components/ui/button';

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
    agent: { id: number; name: string } | null;
    contacts_total: number;
    contacts_pending: number;
    contacts_excluded: number;
    calls_total: number;
    calls_answered: number;
    qualified: number;
    calling_hours_start: string;
    calling_hours_end: string;
    timezone: string;
}

const props = defineProps<{
    campaigns: Campaign[];
    agents: { id: number; name: string; business_name: string }[];
    numbers: { id: number; e164: string; label: string | null }[];
    defaults: Record<string, any>;
    timezone: string;
}>();

const showForm = ref(props.campaigns.length === 0);
const form = useForm({
    name: '',
    agent_id: props.agents[0]?.id ?? '',
    phone_number_id: props.numbers[0]?.id ?? '',
    objective: 'lead_qualification',
    timezone: props.timezone,
    calling_hours_start: props.defaults.calling_hours_start as string,
    calling_hours_end: props.defaults.calling_hours_end as string,
    calling_days: [...(props.defaults.calling_days as number[])],
    max_concurrent: props.defaults.max_concurrent as number,
    daily_call_limit: props.defaults.daily_call_limit as number,
    max_attempts: props.defaults.max_attempts as number,
    retry_interval_minutes: props.defaults.retry_interval_minutes as number,
    max_call_seconds: props.defaults.max_call_seconds as number,
});

const dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
function toggleDay(d: number) {
    const i = form.calling_days.indexOf(d);
    if (i >= 0) form.calling_days.splice(i, 1);
    else form.calling_days.push(d);
}

const importing = ref<number | null>(null);
const csv = ref('name,phone,company,job_title,country,timezone,consent_status,consent_source,consent_evidence\n');
function importCsv(c: Campaign) {
    router.post(`/ai-calling/campaigns/${c.id}/contacts`, { csv: csv.value }, { preserveScroll: true, onSuccess: () => (importing.value = null) });
}
function readFile(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0];
    if (f) f.text().then((t) => (csv.value = t));
}
function act(c: Campaign, action: 'start' | 'pause' | 'resume' | 'stop') {
    if (action === 'stop' && !confirm('Stop this campaign for good?')) return;
    router.post(`/ai-calling/campaigns/${c.id}/status`, { action }, { preserveScroll: true });
}
const pill: Record<string, string> = {
    running: 'bg-green-100 text-green-700',
    paused: 'bg-amber-100 text-amber-700',
    stopped: 'bg-red-100 text-red-700',
    draft: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head title="AI Calling Campaigns" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <div class="mb-4 flex items-center justify-between">
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><Megaphone class="size-6" /> Campaigns</h1>
            <Button v-if="agents.length && numbers.length" @click="showForm = !showForm"><Plus class="mr-2 size-4" /> New campaign</Button>
        </div>
        <AiCallingTabs />

        <EmptyState v-if="!agents.length || !numbers.length" :icon="Megaphone" :title="!agents.length && !numbers.length ? 'Two quick things first' : 'One more thing first'" :description="!agents.length && !numbers.length ? 'A campaign needs a published voice agent and a phone number. Set them up, then come back here.' : !agents.length ? 'Publish a voice agent, then come back here to create your campaign.' : 'Add a phone number to call from, then come back here to create your campaign.'">
            <Button as-child><Link href="/ai-calling">Go to setup</Link></Button>
        </EmptyState>

        <form v-if="showForm && agents.length && numbers.length" class="mb-8 space-y-4 rounded-lg border bg-card p-5" @submit.prevent="form.post('/ai-calling/campaigns', { preserveScroll: true, onSuccess: () => { showForm = false; form.reset('name'); } })">
            <div class="grid gap-3 md:grid-cols-2">
                <input v-model="form.name" placeholder="Campaign name" class="h-9 rounded-md border bg-background px-3 text-sm" required />
                <AppSelect v-model="form.objective" class="h-9 rounded-md border bg-background px-3 text-sm">
                    <option value="lead_qualification">Lead qualification</option>
                    <option value="appointment_booking">Appointment booking</option>
                    <option value="follow_up">Follow-up</option>
                    <option value="event_registration">Event registration</option>
                </AppSelect>
                <AppSelect v-model="form.agent_id" class="h-9 rounded-md border bg-background px-3 text-sm">
                    <option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }} · {{ a.business_name }}</option>
                </AppSelect>
                <AppSelect v-model="form.phone_number_id" class="h-9 rounded-md border bg-background px-3 text-sm">
                    <option v-for="n in numbers" :key="n.id" :value="n.id">{{ n.e164 }}{{ n.label ? ' · ' + n.label : '' }}</option>
                </AppSelect>
            </div>
            <div class="grid gap-3 md:grid-cols-4">
                <label class="text-xs">Calling from<input v-model="form.calling_hours_start" type="time" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Calling until<input v-model="form.calling_hours_end" type="time" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Max simultaneous calls<input v-model.number="form.max_concurrent" type="number" min="1" max="10" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Daily call limit<input v-model.number="form.daily_call_limit" type="number" min="1" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Max attempts per contact<input v-model.number="form.max_attempts" type="number" min="1" max="5" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Retry after (minutes)<input v-model.number="form.retry_interval_minutes" type="number" min="15" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs">Max call length (seconds)<input v-model.number="form.max_call_seconds" type="number" min="60" max="1500" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
                <label class="text-xs md:col-span-2">Fallback time zone<input v-model="form.timezone" class="mt-1 h-9 w-full rounded-md border bg-background px-3 text-sm" /></label>
            </div>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="(d, i) in dayNames"
                    :key="d"
                    type="button"
                    class="rounded-md border px-3 py-1 text-xs"
                    :class="form.calling_days.includes(i + 1) ? 'border-primary bg-primary/10' : 'text-muted-foreground'"
                    @click="toggleDay(i + 1)"
                >
                    {{ d }}
                </button>
            </div>
            <p class="text-xs text-muted-foreground">Calls follow each contact's own time zone when known, so nobody is called outside these hours.</p>
            <div v-if="Object.keys(form.errors).length" class="text-sm text-destructive">{{ Object.values(form.errors)[0] }}</div>
            <Button type="submit" :disabled="form.processing">Create campaign</Button>
        </form>

        <EmptyState v-if="!campaigns.length && !showForm && agents.length && numbers.length" :icon="Megaphone" title="Launch your first campaign" description="Choose an agent, add contacts who agreed to be called and start. Calls only happen inside your allowed hours.">
            <Button @click="showForm = true"><Plus class="mr-2 size-4" /> New campaign</Button>
        </EmptyState>

        <div class="space-y-3">
            <div v-for="c in campaigns" :key="c.id" class="rounded-lg border bg-card p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="font-medium">{{ c.name }}</span>
                            <span class="rounded-full px-2 py-0.5 text-xs" :class="pill[c.status] ?? pill.draft">{{ c.status }}</span>
                        </div>
                        <div class="text-xs text-muted-foreground">
                            Agent {{ c.agent?.name }} · {{ c.calling_hours_start }}–{{ c.calling_hours_end }} · {{ c.objective.replace('_', ' ') }}
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <Button v-if="c.status === 'draft'" size="sm" @click="act(c, 'start')"><Play class="mr-1 size-4" /> Start</Button>
                        <Button v-if="c.status === 'paused'" size="sm" @click="act(c, 'resume')"><Play class="mr-1 size-4" /> Resume</Button>
                        <Button v-if="c.status === 'running'" size="sm" variant="outline" @click="act(c, 'pause')"><Pause class="mr-1 size-4" /> Pause</Button>
                        <Button v-if="['running', 'paused', 'draft'].includes(c.status)" size="sm" variant="outline" @click="act(c, 'stop')"><Square class="mr-1 size-4" /> Stop</Button>
                        <Button size="sm" variant="outline" @click="importing = importing === c.id ? null : c.id"><Upload class="mr-1 size-4" /> Contacts</Button>
                    </div>
                </div>
                <div class="mt-3 grid grid-cols-3 gap-2 text-center text-xs md:grid-cols-6">
                    <div><div class="text-lg font-semibold">{{ c.contacts_total }}</div>contacts</div>
                    <div><div class="text-lg font-semibold">{{ c.contacts_pending }}</div>waiting</div>
                    <div><div class="text-lg font-semibold">{{ c.contacts_excluded }}</div>excluded</div>
                    <div><div class="text-lg font-semibold">{{ c.calls_total }}</div>calls</div>
                    <div><div class="text-lg font-semibold">{{ c.calls_answered }}</div>answered</div>
                    <div><div class="text-lg font-semibold">{{ c.qualified }}</div>qualified</div>
                </div>

                <div v-if="importing === c.id" class="mt-4 space-y-2 border-t pt-4">
                    <p class="text-xs text-muted-foreground">
                        Phones need a country code (+44...). Only contacts with <code>consent_status</code> of opted_in or callback_requested
                        <strong>and</strong> a <code>consent_evidence</code> note will ever be called. Everyone else is stored but blocked.
                    </p>
                    <input type="file" accept=".csv,text/csv" class="text-xs" @change="readFile" />
                    <textarea v-model="csv" rows="6" class="w-full rounded-md border bg-background p-2 font-mono text-xs" />
                    <Button size="sm" @click="importCsv(c)">Import contacts</Button>
                </div>
            </div>
        </div>
    </div>
</template>
