<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import HeroPanel from '@/components/ai-calling/HeroPanel.vue';
import PageLinks from '@/components/ai-calling/PageLinks.vue';
import StatCard from '@/components/ai-calling/StatCard.vue';
import { Button } from '@/components/ui/button';
import EmptyState from '@/components/ui/EmptyState.vue';
import {
    Clock,
    Coins,
    Gauge,
    Hash,
    Mail,
    PhoneCall,
    PhoneOutgoing,
    Plus,
    SlidersHorizontal,
} from '@lucide/vue';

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
    usage: {
        balance: number;
        minutes: number;
        calls: number;
        low: boolean;
        unlimited: boolean;
    };
    ledger: {
        data: Row[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    rates: {
        credit_value_cents: number;
        low_balance: number;
        approx_credits_per_minute: number;
    };
    purchase_url: string | null;
    support_email: string | null;
}>();

const hero = computed(() => {
    if (props.usage.unlimited) {
        return {
            title: 'Unlimited',
            text: 'Your plan includes unlimited AI calling. No credits are needed. Usage is still tracked below.',
        };
    }

    const title = `${props.usage.balance.toLocaleString()} credits`;

    if (props.usage.balance <= 0) {
        return {
            title,
            text: 'You are out of credits. Campaigns are waiting and no calls will be placed until you add more.',
        };
    }

    if (props.usage.low) {
        return {
            title,
            text: 'Credits are running low. Calls pause when the balance reaches zero.',
        };
    }

    const minutes = Math.floor(
        props.usage.balance /
            Math.max(0.1, props.rates.approx_credits_per_minute),
    );

    return {
        title,
        text: `About ${minutes.toLocaleString()} minutes of calling left. You get a warning below ${props.rates.low_balance} credits.`,
    };
});

const types: Record<
    string,
    { label: string; icon: typeof Coins; tone: string }
> = {
    call_charge: {
        label: 'Call',
        icon: PhoneOutgoing,
        tone: 'bg-blue-500/10 text-blue-600 dark:text-blue-300',
    },
    credit_purchase: {
        label: 'Credits added',
        icon: Plus,
        tone: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-300',
    },
    admin_grant: {
        label: 'Credits added',
        icon: Plus,
        tone: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-300',
    },
    admin_adjustment: {
        label: 'Adjustment',
        icon: SlidersHorizontal,
        tone: 'bg-violet-500/10 text-violet-600 dark:text-violet-300',
    },
    number_fee: {
        label: 'Number fee',
        icon: Hash,
        tone: 'bg-amber-500/10 text-amber-600 dark:text-amber-300',
    },
};
const type = (key: string) =>
    types[key] ?? {
        label: key,
        icon: Coins,
        tone: 'bg-muted text-muted-foreground',
    };
const when = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleString(undefined, {
              month: 'short',
              day: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';
const fmt = (n: number) =>
    (n > 0 ? '+' : '') +
    n.toLocaleString(undefined, { maximumFractionDigits: 2 });
</script>

<template>
    <Head title="AI Calling Credits" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold">
            <Coins class="size-6" /> Credits
        </h1>
        <AiCallingTabs />

        <HeroPanel
            eyebrow="Calling balance"
            :title="hero.title"
            :text="hero.text"
        >
            <template v-if="!usage.unlimited" #actions>
                <Button v-if="purchase_url" as-child size="lg">
                    <a :href="purchase_url" target="_blank" rel="noopener"
                        ><Plus class="size-4" /> Buy credits</a
                    >
                </Button>
                <Button v-else-if="support_email" as-child size="lg">
                    <a
                        :href="`mailto:${support_email}?subject=AI Calling credits`"
                        ><Mail class="size-4" /> Contact us for credits</a
                    >
                </Button>
                <span
                    v-else
                    class="rounded-full bg-white/10 px-4 py-2 text-sm ring-1 ring-white/10"
                    >Ask your admin to add credits.</span
                >
            </template>
        </HeroPanel>

        <div
            class="mt-6 grid gap-3"
            :class="usage.unlimited ? 'sm:grid-cols-2' : 'sm:grid-cols-3'"
        >
            <StatCard
                :icon="Clock"
                tone="violet"
                label="Minutes called"
                :value="usage.minutes.toLocaleString()"
            />
            <StatCard
                :icon="PhoneCall"
                tone="emerald"
                label="Calls completed"
                :value="usage.calls.toLocaleString()"
            />
            <StatCard
                v-if="!usage.unlimited"
                :icon="Gauge"
                label="Credits per minute"
                :value="`≈ ${rates.approx_credits_per_minute}`"
            />
        </div>

        <h2 class="mt-6 mb-3 text-lg font-semibold">Recent activity</h2>
        <EmptyState
            v-if="!ledger.data.length"
            :icon="Coins"
            title="No usage yet"
            description="Calls and any credit top-ups will be listed here."
        />
        <ul
            v-else
            class="divide-y overflow-hidden rounded-2xl border bg-card shadow-sm"
        >
            <li
                v-for="r in ledger.data"
                :key="r.id"
                class="flex items-center gap-3 p-4 text-sm transition hover:bg-muted/40"
            >
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-xl"
                    :class="type(r.type).tone"
                >
                    <component :is="type(r.type).icon" class="size-5" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">{{ type(r.type).label }}</div>
                    <div class="text-xs text-muted-foreground">
                        {{ when(r.at)
                        }}<span v-if="r.description">
                            · {{ r.description }}</span
                        >
                    </div>
                </div>
                <div
                    class="shrink-0 rounded-full px-3 py-1 font-semibold tabular-nums"
                    :class="
                        r.credits > 0
                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                            : 'bg-muted'
                    "
                >
                    {{ fmt(r.credits) }}
                </div>
            </li>
        </ul>
        <PageLinks :links="ledger.links" preserve-scroll />
    </div>
</template>
