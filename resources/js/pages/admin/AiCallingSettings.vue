<script setup lang="ts">
import FlashBanner from '@/components/ui/FlashBanner.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Building2, Coins, Gauge, Link2, Phone, SlidersHorizontal } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling settings', href: '/admin/ai-calling-settings' },
        ],
    },
});

interface Setting {
    key: string;
    type: 'bool' | 'int' | 'float' | 'string';
    group: string;
    label: string;
    hint: string;
    value: unknown;
    customised: boolean;
}
interface Org {
    id: number;
    name: string;
    emails: string[];
    balance: number;
    unlimited: 'default' | 'on' | 'off';
    max_numbers: number | null;
    max_daily_calls: number | null;
}

const props = defineProps<{ settings: Setting[]; orgs: Org[]; q: string; publicAddress: boolean }>();

const groups = [
    { key: 'plan', title: 'Plan', blurb: 'How calling is paid for.', icon: SlidersHorizontal },
    { key: 'numbers', title: 'Phone numbers', blurb: 'What customers can do with numbers.', icon: Phone },
    { key: 'pricing', title: 'Pricing', blurb: 'How call cost turns into credits.', icon: Coins },
    { key: 'capacity', title: 'Capacity', blurb: 'Limits that protect your provider plan.', icon: Gauge },
    { key: 'links', title: 'Customer links', blurb: 'Shown on the customer Credits page.', icon: Link2 },
];

const initial = Object.fromEntries(props.settings.map((s) => [s.key, s.value ?? (s.type === 'bool' ? false : '')]));
const values = reactive<Record<string, unknown>>({ ...initial });
const saving = ref(false);

// Settings that only matter while another one is on (true) or off (false). They are hidden otherwise,
// so nothing looks like it works on its own when it does not.
const dependsOn: Record<string, { key: string; on: boolean }> = {
    shared_daily_calls: { key: 'shared_numbers', on: true },
    allow_number_purchase: { key: 'shared_numbers', on: false },
    max_numbers: { key: 'shared_numbers', on: false },
    number_monthly_fee_credits: { key: 'shared_numbers', on: false },
};
const visible = (key: string) => {
    const d = dependsOn[key];

    return !d || Boolean(values[d.key]) === d.on;
};
const shown = (group: string) => props.settings.filter((x) => x.group === group && visible(x.key));
const sharedOn = computed(() => Boolean(values.shared_numbers));

const changed = computed(() => props.settings.filter((s) => values[s.key] !== initial[s.key]).map((s) => s.key));

function save() {
    const payload: Record<string, unknown> = {};
    for (const key of changed.value) payload[key] = values[key];
    saving.value = true;
    router.put('/admin/ai-calling-settings', payload, { preserveScroll: true, onFinish: () => (saving.value = false) });
}
function resetToDefault(key: string) {
    router.put('/admin/ai-calling-settings', { [key]: null }, { preserveScroll: true });
}

const search = ref(props.q);
const rows = reactive<Record<number, { unlimited: string; max_numbers: string | number | null; max_daily_calls: string | number | null }>>(
    Object.fromEntries(props.orgs.map((o) => [o.id, { unlimited: o.unlimited, max_numbers: o.max_numbers, max_daily_calls: o.max_daily_calls }])),
);
function find() {
    router.get('/admin/ai-calling-settings', search.value ? { q: search.value } : {}, { preserveState: false });
}
function saveOrg(o: Org) {
    const r = rows[o.id];
    router.put('/admin/ai-calling-settings/organization', { organization_id: o.id, unlimited: r.unlimited, max_numbers: r.max_numbers === '' ? null : r.max_numbers, max_daily_calls: r.max_daily_calls === '' ? null : r.max_daily_calls }, { preserveScroll: true });
}
</script>

<template>
    <Head title="AI Calling settings" />
    <div class="mx-auto max-w-4xl space-y-6 p-4 pb-24 md:p-6">
        <div>
            <FlashBanner />
            <h1 class="flex items-center gap-2 text-2xl font-semibold"><SlidersHorizontal class="size-6" /> AI Calling settings</h1>
            <p class="text-sm text-muted-foreground">Changes apply to everyone straight away. Anything you leave alone keeps its built-in default.</p>
        </div>

        <div v-if="!publicAddress" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300">
            This server's web address is not public yet. Calls still work, but results arrive by checking every minute and agents cannot book meetings during a call. After moving to a public
            address, publish each agent again.
        </div>

        <section v-for="g in groups.filter((x) => shown(x.key).length)" :key="g.key" class="rounded-xl border border-border bg-card shadow-sm">
            <header class="flex items-center gap-3 border-b border-border p-4">
                <div class="flex size-9 items-center justify-center rounded-xl border border-border bg-white shadow-sm dark:bg-muted">
                    <component :is="g.icon" class="size-4 text-primary" />
                </div>
                <div class="min-w-0 flex-1">
                    <h2 class="font-medium">{{ g.title }}</h2>
                    <p class="text-xs text-muted-foreground">{{ g.blurb }}</p>
                </div>
                <Button v-if="g.key === 'numbers'" as-child size="sm" variant="outline">
                    <Link href="/admin/ai-calling-numbers">Buy or manage numbers</Link>
                </Button>
            </header>
            <div class="divide-y divide-border">
                <div v-for="s in shown(g.key)" :key="s.key" class="flex flex-wrap items-center justify-between gap-4 p-4">
                    <div class="min-w-0 flex-1 basis-64">
                        <div class="text-sm font-medium">{{ s.label }}</div>
                        <div class="text-xs text-muted-foreground">{{ s.hint }}</div>
                        <button v-if="s.customised" type="button" class="mt-1 text-xs text-primary hover:underline" @click="resetToDefault(s.key)">Use built-in default</button>
                        <div
                            v-if="s.key === 'shared_numbers' && values[s.key]"
                            class="mt-3 rounded-lg border border-primary/30 bg-primary/5 p-3 text-sm"
                        >
                            Next step: buy or add the numbers everyone will call from.
                            <Link href="/admin/ai-calling-numbers" class="font-medium text-primary hover:underline">Go to Calling numbers →</Link>
                        </div>
                    </div>
                    <div class="shrink-0">
                        <Switch v-if="s.type === 'bool'" :model-value="Boolean(values[s.key])" @update:model-value="(v: boolean) => (values[s.key] = v)" />
                        <input
                            v-else
                            v-model="values[s.key] as string"
                            :type="s.type === 'string' ? 'text' : 'number'"
                            :step="s.type === 'float' ? '0.01' : '1'"
                            min="0"
                            class="h-9 w-56 rounded-md border bg-background px-3 text-sm"
                        />
                    </div>
                </div>
            </div>
        </section>

        <section class="rounded-xl border border-border bg-card shadow-sm">
            <header class="flex items-center gap-3 border-b border-border p-4">
                <div class="flex size-9 items-center justify-center rounded-xl border border-border bg-white shadow-sm dark:bg-muted">
                    <Building2 class="size-4 text-primary" />
                </div>
                <div>
                    <h2 class="font-medium">Per-workspace overrides</h2>
                    <p class="text-xs text-muted-foreground">Give one customer unlimited calling, or their own number limit, without changing anyone else.</p>
                </div>
            </header>
            <form class="flex gap-2 border-b border-border p-4" @submit.prevent="find">
                <input v-model="search" placeholder="Search by workspace name or email" aria-label="Search by workspace name or email" class="h-9 flex-1 rounded-md border bg-background px-3 text-sm" />
                <Button type="submit" variant="outline">Search</Button>
            </form>
            <div v-if="!orgs.length" class="p-6 text-center text-sm text-muted-foreground">No workspaces found.</div>
            <div class="divide-y divide-border">
                <div v-for="o in orgs" :key="o.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div class="min-w-0 flex-1 basis-64">
                        <div class="truncate text-sm font-medium">{{ o.name }}</div>
                        <div v-if="o.emails.length" class="flex gap-1 text-xs text-muted-foreground" :title="o.emails.join(', ')">
                            <span class="truncate">{{ o.emails[0] }}</span>
                            <span v-if="o.emails.length > 1" class="shrink-0">+{{ o.emails.length - 1 }} more</span>
                        </div>
                        <div class="text-xs text-muted-foreground">{{ o.balance.toLocaleString() }} credits</div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <AppSelect v-model="rows[o.id].unlimited" class="w-44">
                            <option value="default">Follow platform</option>
                            <option value="on">Unlimited</option>
                            <option value="off">Uses credits</option>
                        </AppSelect>
                        <input v-if="!sharedOn" v-model="rows[o.id].max_numbers" type="number" min="0" placeholder="Max numbers" class="h-9 w-32 rounded-md border bg-background px-3 text-sm" />
                        <input v-if="sharedOn" v-model="rows[o.id].max_daily_calls" type="number" min="0" placeholder="Calls a day" aria-label="Calls a day on shared numbers" class="h-9 w-32 rounded-md border bg-background px-3 text-sm" />
                        <Button size="sm" @click="saveOrg(o)">Save</Button>
                    </div>
                </div>
            </div>
        </section>

        <div class="fixed inset-x-0 bottom-0 z-30 border-t border-border bg-card/95 p-3 backdrop-blur">
            <div class="mx-auto flex max-w-4xl items-center justify-between gap-3">
                <span class="text-sm text-muted-foreground">{{ changed.length ? `${changed.length} unsaved change${changed.length === 1 ? '' : 's'}` : 'No unsaved changes' }}</span>
                <Button :disabled="!changed.length || saving" @click="save">{{ saving ? 'Saving…' : 'Save changes' }}</Button>
            </div>
        </div>
    </div>
</template>
