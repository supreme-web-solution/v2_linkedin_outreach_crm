<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import { Head } from '@inertiajs/vue3';
import { Coins } from '@lucide/vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Credits', href: '/ai-calling/credits' },
        ],
    },
});

interface Row {
    id: number;
    type: string;
    credits: number;
    description: string | null;
    at: string | null;
}

const props = defineProps<{
    usage: { balance: number; minutes: number; calls: number; low: boolean; unlimited: boolean };
    ledger: Row[];
    rates: { credit_value_cents: number; low_balance: number; approx_credits_per_minute: number };
    purchase_url: string | null;
    support_email: string | null;
}>();

const label: Record<string, string> = {
    call_charge: 'Call',
    credit_purchase: 'Credits added',
    admin_grant: 'Credits added',
    admin_adjustment: 'Adjustment',
    number_fee: 'Number fee',
};
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const fmt = (n: number) => (n > 0 ? '+' : '') + n.toLocaleString(undefined, { maximumFractionDigits: 2 });
</script>

<template>
    <Head title="AI Calling Credits" />
    <div class="mx-auto max-w-4xl p-4 md:p-6">
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold"><Coins class="size-6" /> Credits</h1>
        <AiCallingTabs />

        <div v-if="usage.unlimited" class="mb-4 rounded-lg border border-green-300 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950/40 dark:text-green-300">
            Your plan includes unlimited AI calling. No credits are needed. Usage is still tracked below.
        </div>
        <div v-else-if="usage.balance <= 0" class="mb-4 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
            You are out of credits. Campaigns are waiting and no calls will be placed until you add more.
        </div>
        <div v-else-if="usage.low" class="mb-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300">
            Credits are running low. Calls pause when the balance reaches zero.
        </div>

        <div class="mb-6 grid gap-3 sm:grid-cols-3">
            <div class="rounded-lg border bg-card p-4">
                <div class="text-xs text-muted-foreground">Balance</div>
                <div class="mt-1 text-3xl font-semibold" :class="usage.low ? 'text-destructive' : ''">{{ usage.unlimited ? 'Unlimited' : usage.balance.toLocaleString() }}</div>
            </div>
            <div class="rounded-lg border bg-card p-4">
                <div class="text-xs text-muted-foreground">Minutes called</div>
                <div class="mt-1 text-3xl font-semibold">{{ usage.minutes.toLocaleString() }}</div>
            </div>
            <div class="rounded-lg border bg-card p-4">
                <div class="text-xs text-muted-foreground">Calls completed</div>
                <div class="mt-1 text-3xl font-semibold">{{ usage.calls.toLocaleString() }}</div>
            </div>
        </div>

        <div v-if="!usage.unlimited" class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-card p-4">
            <div class="text-sm">
                <div class="font-medium">Need more credits?</div>
                <div class="text-muted-foreground">
                    About {{ rates.approx_credits_per_minute }} credits per minute of calling. You get a warning when the balance drops below {{ rates.low_balance }}.
                </div>
            </div>
            <a
                v-if="purchase_url"
                :href="purchase_url"
                target="_blank"
                rel="noopener"
                class="inline-flex h-9 items-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground"
            >
                Buy credits
            </a>
            <a v-else-if="support_email" :href="`mailto:${support_email}?subject=AI Calling credits`" class="inline-flex h-9 items-center rounded-md border px-4 text-sm font-medium">
                Contact us for credits
            </a>
            <span v-else class="text-sm text-muted-foreground">Ask your admin to add credits.</span>
        </div>

        <h2 class="mb-2 text-sm font-medium">Recent activity</h2>
        <EmptyState v-if="!ledger.length" :icon="Coins" title="No usage yet" description="Calls and any credit top-ups will be listed here." />
        <ul v-else class="divide-y rounded-lg border bg-card">
            <li v-for="r in ledger" :key="r.id" class="flex items-center justify-between gap-3 p-3 text-sm">
                <div class="min-w-0">
                    <div>{{ label[r.type] ?? r.type }}<span v-if="r.description" class="text-muted-foreground"> · {{ r.description }}</span></div>
                    <div class="text-xs text-muted-foreground">{{ when(r.at) }}</div>
                </div>
                <div class="shrink-0 font-medium" :class="r.credits > 0 ? 'text-green-600' : ''">{{ fmt(r.credits) }}</div>
            </li>
        </ul>
    </div>
</template>
