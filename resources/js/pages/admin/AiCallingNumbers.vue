<script setup lang="ts">
import FlashBanner from '@/components/ui/FlashBanner.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { PhoneCall, PhoneForwarded, Plus, ShieldCheck, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Calling numbers', href: '/admin/ai-calling-numbers' },
        ],
    },
});

interface SharedNumber {
    id: number;
    e164: string;
    label: string | null;
    status: string;
    forward_to: string | null;
    last_error: string | null;
}
interface Pending {
    e164: string;
    country: string;
    state: 'waiting' | 'action' | 'setup' | 'declined';
    reason: string | null;
    verify_url: string | null;
}

const props = defineProps<{
    sharedMode: boolean;
    ready: boolean;
    problem: string | null;
    numbers: SharedNumber[];
    free: { e164: string; country: string }[];
    pending: Pending[];
    idCheck: string[];
    unfinishedCampaigns: number;
    ownNumbers: number;
}>();

const page = usePage();
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);

const countries = [
    { code: 'US', name: 'United States' },
    { code: 'GB', name: 'United Kingdom' },
    { code: 'CA', name: 'Canada' },
    { code: 'AU', name: 'Australia' },
    { code: 'IE', name: 'Ireland' },
    { code: 'DE', name: 'Germany' },
    { code: 'FR', name: 'France' },
    { code: 'ES', name: 'Spain' },
    { code: 'NZ', name: 'New Zealand' },
];
const countryName = (code: string) => countries.find((c) => c.code === code)?.name ?? code;
const pendingText = {
    waiting: 'Waiting for approval, usually 1 to 3 business days',
    action: 'Needs attention at the number provider',
    setup: 'Being set up',
    declined: 'Not approved',
};

// The carrier's raw errors are not readable, so the common ones are put in plain words.
function explain(error: string | null): string {
    if (!error) return '';
    if (/WhatsApp verification/i.test(error)) {
        return 'This number is in the middle of a WhatsApp verification at your number provider, so it cannot be used for calls yet. Wait for that to finish (or finish it there), then press Try again.';
    }
    if (/already in use|in use by/i.test(error)) {
        return 'This number is already attached to something else at your number provider.';
    }
    return 'The number provider could not finish setting this number up. Press Try again, and contact support if it keeps happening.';
}

const active = computed(() => props.numbers.filter((n) => n.status === 'active'));
const busy = ref<string | null>(null);

function toggle(on: boolean) {
    router.put('/admin/ai-calling-numbers/mode', { on }, { preserveScroll: true, onStart: () => (busy.value = 'mode'), onFinish: () => (busy.value = null) });
}

// Adding a number
const adding = ref(false);
const country = ref('US');
const areaCode = ref('');
const label = ref('');
const searching = ref(false);
const searched = ref(false);
const results = ref<{ e164: string; locality: string | null }[]>([]);
const searchMessage = ref('');
const needsCheck = computed(() => props.idCheck.includes(country.value));
const askAnother = ref('');

watch(country, () => {
    results.value = [];
    searched.value = false;
    searchMessage.value = '';
});

async function search() {
    searching.value = true;
    searchMessage.value = '';
    try {
        const q = new URLSearchParams({ country: country.value, ...(areaCode.value ? { area_code: areaCode.value } : {}) });
        const res = await fetch(`/admin/ai-calling-numbers/search?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await res.json();
        results.value = data.numbers ?? [];
        searchMessage.value = data.message ?? '';
        searched.value = true;
    } catch {
        searchMessage.value = 'We could not search for numbers right now. Please try again.';
    } finally {
        searching.value = false;
    }
}

function buy(e164: string, another = false) {
    askAnother.value = '';
    router.post(
        '/admin/ai-calling-numbers/buy',
        { e164, country: country.value, label: label.value || null, another },
        {
            preserveScroll: true,
            onStart: () => (busy.value = e164),
            onFinish: () => (busy.value = null),
            onError: (e) => {
                if (e.another_number) askAnother.value = e164;
            },
            onSuccess: () => {
                results.value = [];
                searched.value = false;
                label.value = '';
            },
        },
    );
}

function connect(e164: string) {
    router.post('/admin/ai-calling-numbers/connect', { e164, label: label.value || null }, {
        preserveScroll: true,
        onStart: () => (busy.value = e164),
        onFinish: () => (busy.value = null),
    });
}

function verify() {
    router.post('/admin/ai-calling-numbers/id-check', { country: country.value }, { onStart: () => (busy.value = 'verify'), onFinish: () => (busy.value = null) });
}

// Removing a number needs a second click, since it stops calls from it for everyone.
const removing = ref<number | null>(null);
function remove(n: SharedNumber) {
    router.delete(`/admin/ai-calling-numbers/${n.id}`, {
        preserveScroll: true,
        onStart: () => (busy.value = `rm${n.id}`),
        onFinish: () => {
            busy.value = null;
            removing.value = null;
        },
    });
}

// Where callers who ring a number back are sent.
const forwards = ref<Record<number, string>>(Object.fromEntries(props.numbers.map((n) => [n.id, n.forward_to ?? ''])));
watch(() => props.numbers, (list) => {
    forwards.value = Object.fromEntries(list.map((n) => [n.id, n.forward_to ?? '']));
});
function saveForward(n: SharedNumber) {
    router.put(`/admin/ai-calling-numbers/${n.id}/forward`, { forward_to: forwards.value[n.id] || null }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Calling numbers" />
    <div class="mx-auto max-w-4xl space-y-6 p-4 pb-16 md:p-6">
        <div>
            <FlashBanner />
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><PhoneCall class="size-6" /> Calling numbers</h1>
            <p class="text-sm text-muted-foreground">
                Buy the numbers here and every workspace can call from them. Customers no longer have to get a number of their own.
            </p>
        </div>

        <div v-if="!ready" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300">
            The calling providers are not connected on this server yet, so numbers cannot be bought or added.
        </div>
        <div v-else-if="problem" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300">{{ problem }}</div>

        <!-- Switch -->
        <section class="rounded-xl border border-border bg-card p-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="min-w-0 flex-1 basis-72">
                    <h2 class="font-medium">Everyone uses these numbers</h2>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="sharedMode">
                            On. Every workspace's agents and campaigns call from the numbers below. Their own numbers are not used, and the buy and connect options are hidden from them.
                        </template>
                        <template v-else>
                            Off. Each workspace uses the numbers it connected itself. Turn this on to make everyone call from the numbers below instead.
                        </template>
                    </p>
                    <p v-if="!sharedMode && !active.length" class="mt-1 text-xs text-amber-700 dark:text-amber-300">Add a number below before turning this on.</p>
                    <p v-if="!sharedMode && ownNumbers" class="mt-1 text-xs text-muted-foreground">
                        {{ ownNumbers }} number{{ ownNumbers === 1 ? ' is' : 's are' }} connected by customers. They stay connected, but are not used while this is on.
                    </p>
                </div>
                <Switch :model-value="sharedMode" :disabled="busy === 'mode' || (!sharedMode && !active.length)" @update:model-value="toggle" />
            </div>
        </section>

        <!-- Numbers -->
        <section class="rounded-xl border border-border bg-card shadow-sm">
            <header class="flex items-center justify-between gap-3 border-b border-border p-4">
                <div>
                    <h2 class="font-medium">Your numbers</h2>
                    <p class="text-xs text-muted-foreground">Calls go out from the number that matches the person's country when there is one.</p>
                </div>
                <Button size="sm" :disabled="!ready" @click="adding = !adding"><Plus class="size-4" /> Add a number</Button>
            </header>

            <div v-if="!numbers.length" class="p-8 text-center text-sm text-muted-foreground">No shared numbers yet. Add one to get started.</div>

            <div class="divide-y divide-border">
                <div v-for="n in numbers" :key="n.id" class="space-y-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="font-medium tabular-nums">{{ n.e164 }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs"
                                    :class="n.status === 'active' ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'"
                                >{{ n.status === 'active' ? 'Ready' : n.status === 'error' ? 'Needs attention' : 'Setting up' }}</span>
                            </div>
                            <div v-if="n.label" class="text-xs text-muted-foreground">{{ n.label }}</div>
                            <div v-if="n.last_error && n.status !== 'active'" class="mt-1 max-w-xl text-xs text-red-600 dark:text-red-400">{{ explain(n.last_error) }}</div>
                        </div>
                        <div v-if="removing === n.id" class="flex items-center gap-2 text-sm">
                            <span class="text-muted-foreground">Stop everyone calling from this number?</span>
                            <Button size="sm" variant="destructive" :disabled="busy === `rm${n.id}`" @click="remove(n)">Remove</Button>
                            <Button size="sm" variant="outline" @click="removing = null">Keep</Button>
                        </div>
                        <div v-else class="flex items-center gap-2">
                            <Button v-if="n.status === 'error'" size="sm" :disabled="busy === n.e164" @click="connect(n.e164)">Try again</Button>
                            <Button size="sm" variant="outline" @click="removing = n.id"><Trash2 class="size-4" /> Remove</Button>
                        </div>
                    </div>
                    <form v-if="n.status === 'active'" class="flex flex-wrap items-center gap-2" @submit.prevent="saveForward(n)">
                        <PhoneForwarded class="size-4 text-muted-foreground" />
                        <label class="text-xs text-muted-foreground" :for="`fw${n.id}`">When nobody matches a callback, ring</label>
                        <input
                            :id="`fw${n.id}`"
                            v-model="forwards[n.id]"
                            placeholder="+234… (leave empty for nobody)"
                            class="h-8 w-56 rounded-md border bg-background px-2 text-sm"
                        />
                        <Button type="submit" size="sm" variant="outline">Save</Button>
                    </form>
                    <p v-if="errors.forward_to && removing === null" class="text-xs text-red-600 dark:text-red-400">{{ errors.forward_to }}</p>
                </div>
            </div>
        </section>

        <!-- Waiting numbers -->
        <section v-if="pending.length" class="rounded-xl border border-border bg-card shadow-sm">
            <header class="border-b border-border p-4"><h2 class="font-medium">Numbers on their way</h2></header>
            <div class="divide-y divide-border">
                <div v-for="p in pending" :key="p.e164" class="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
                    <div>
                        <span class="font-medium tabular-nums">{{ p.e164 }}</span>
                        <span class="ml-2 text-muted-foreground">{{ countryName(p.country) }}</span>
                    </div>
                    <div class="text-muted-foreground">
                        {{ pendingText[p.state] }}
                        <span v-if="p.reason" class="block text-xs">{{ p.reason }}</span>
                        <a v-if="p.verify_url" :href="p.verify_url" class="text-primary hover:underline">Finish the identity check</a>
                    </div>
                </div>
            </div>
        </section>

        <!-- Add -->
        <section v-if="adding" class="space-y-5 rounded-xl border border-border bg-card p-4 shadow-sm">
            <h2 class="font-medium">Add a number</h2>

            <div v-if="free.length" class="space-y-2">
                <h3 class="text-sm font-medium">Numbers you already have</h3>
                <p class="text-xs text-muted-foreground">These are in your number account and not used yet. Adding one costs nothing extra.</p>
                <div class="divide-y divide-border rounded-lg border border-border">
                    <div v-for="f in free" :key="f.e164" class="flex items-center justify-between gap-2 p-3 text-sm">
                        <span class="tabular-nums">{{ f.e164 }} <span class="text-muted-foreground">{{ countryName(f.country) }}</span></span>
                        <Button size="sm" :disabled="busy === f.e164" @click="connect(f.e164)">Add</Button>
                    </div>
                </div>
            </div>

            <div class="space-y-3">
                <h3 class="text-sm font-medium">Buy a new number</h3>
                <p class="text-xs text-muted-foreground">A new number is billed monthly to your number account.</p>
                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <label class="mb-1 block text-xs text-muted-foreground" for="cn-country">Country</label>
                        <AppSelect id="cn-country" v-model="country" class="w-52">
                            <option v-for="c in countries" :key="c.code" :value="c.code">{{ c.name }}</option>
                        </AppSelect>
                    </div>
                    <div v-if="!needsCheck">
                        <label class="mb-1 block text-xs text-muted-foreground" for="cn-area">Area code (optional)</label>
                        <input id="cn-area" v-model="areaCode" class="h-9 w-32 rounded-md border bg-background px-3 text-sm" placeholder="415" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs text-muted-foreground" for="cn-label">Name (optional)</label>
                        <input id="cn-label" v-model="label" class="h-9 w-44 rounded-md border bg-background px-3 text-sm" placeholder="Main line" />
                    </div>
                    <Button v-if="!needsCheck" :disabled="searching" @click="search">{{ searching ? 'Searching…' : 'Search' }}</Button>
                </div>

                <div v-if="needsCheck" class="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-muted/40 p-3 text-sm">
                    <ShieldCheck class="size-5 text-primary" />
                    <span class="min-w-0 flex-1 basis-60">Numbers in {{ countryName(country) }} need an identity check first. You'll be sent to a secure page, then the number appears here once approved.</span>
                    <Button :disabled="busy === 'verify'" @click="verify">Verify identity</Button>
                </div>

                <p v-if="searchMessage" class="text-sm text-amber-700 dark:text-amber-300">{{ searchMessage }}</p>
                <p v-if="searched && !results.length && !searchMessage" class="text-sm text-muted-foreground">No numbers found. Try another area code.</p>

                <div v-if="results.length" class="divide-y divide-border rounded-lg border border-border">
                    <div v-for="r in results" :key="r.e164" class="flex items-center justify-between gap-2 p-3 text-sm">
                        <span class="tabular-nums">{{ r.e164 }} <span v-if="r.locality" class="text-muted-foreground">{{ r.locality }}</span></span>
                        <div class="flex items-center gap-2">
                            <span v-if="askAnother === r.e164" class="text-xs text-amber-700 dark:text-amber-300">A number was bought minutes ago. Buy this one too?</span>
                            <Button size="sm" :disabled="busy === r.e164" @click="buy(r.e164, askAnother === r.e164)">
                                {{ askAnother === r.e164 ? 'Yes, buy it too' : 'Buy' }}
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <p v-if="sharedMode && unfinishedCampaigns" class="text-xs text-muted-foreground">
            {{ unfinishedCampaigns }} unfinished campaign{{ unfinishedCampaigns === 1 ? '' : 's' }} across all workspaces call from these numbers.
        </p>
    </div>
</template>
