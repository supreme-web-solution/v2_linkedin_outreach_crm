<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';
import HeroPanel from '@/components/ai-calling/HeroPanel.vue';
import InterestMeter from '@/components/ai-calling/InterestMeter.vue';
import StatCard from '@/components/ai-calling/StatCard.vue';
import StatusPill from '@/components/ai-calling/StatusPill.vue';
import { Button } from '@/components/ui/button';
import {
    CalendarCheck,
    CalendarClock,
    CircleAlert,
    CircleCheck,
    Mail,
    Phone,
    Video,
} from '@lucide/vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Appointments', href: '/ai-calling/appointments' },
        ],
    },
});

interface Row {
    id: number;
    name: string | null;
    company: string | null;
    phone: string | null;
    email: string | null;
    starts_at: string;
    status: string;
    meeting_url: string | null;
    summary: string | null;
    interest_score: number | null;
}

const props = defineProps<{ appointments: Row[] }>();

const now = Date.now();
const isPast = (a: Row) => new Date(a.starts_at).getTime() < now;

/** Soonest first for what is coming, newest first for what is over. */
const upcoming = computed(() =>
    props.appointments
        .filter((a) => !isPast(a))
        .sort((a, b) => Date.parse(a.starts_at) - Date.parse(b.starts_at)),
);
const earlier = computed(() =>
    props.appointments
        .filter(isPast)
        .sort((a, b) => Date.parse(b.starts_at) - Date.parse(a.starts_at)),
);
const groups = computed(() => [
    { title: 'Upcoming', rows: upcoming.value, past: false },
    { title: 'Earlier', rows: earlier.value, past: true },
]);
const confirmed = computed(
    () => upcoming.value.filter((a) => a.status === 'confirmed').length,
);

const part = (iso: string, options: Intl.DateTimeFormatOptions) =>
    new Date(iso).toLocaleString(undefined, options);
</script>

<template>
    <Head title="AI Appointments" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold">
            <CalendarCheck class="size-6" /> Appointments
        </h1>
        <AiCallingTabs />

        <HeroPanel
            v-if="!appointments.length"
            title="No appointments yet"
            text="When your voice agent books a meeting it appears here and on your calendar."
        >
            <template #actions>
                <Button as-child
                    ><Link href="/ai-calling/campaigns"
                        >Go to campaigns</Link
                    ></Button
                >
            </template>
        </HeroPanel>

        <template v-else>
            <div class="mb-6 grid gap-3 sm:grid-cols-3">
                <StatCard
                    :icon="CalendarClock"
                    label="Upcoming"
                    :value="upcoming.length"
                />
                <StatCard
                    :icon="CircleCheck"
                    tone="emerald"
                    label="Confirmed"
                    :value="confirmed"
                />
                <StatCard
                    :icon="CircleAlert"
                    tone="amber"
                    label="Need confirming"
                    :value="upcoming.length - confirmed"
                />
            </div>

            <template v-for="g in groups" :key="g.title">
                <section v-if="g.rows.length" class="mb-6">
                    <h2 class="mb-3 text-lg font-semibold">{{ g.title }}</h2>
                    <div class="space-y-3">
                        <article
                            v-for="a in g.rows"
                            :key="a.id"
                            class="flex gap-4 rounded-2xl border bg-card p-4 shadow-sm transition hover:shadow-md"
                        >
                            <div
                                class="flex w-16 shrink-0 flex-col items-center self-start overflow-hidden rounded-xl border text-center"
                                :class="{ 'opacity-60': g.past }"
                            >
                                <div
                                    class="w-full py-0.5 text-xs font-semibold uppercase"
                                    :class="
                                        g.past
                                            ? 'bg-muted text-muted-foreground'
                                            : 'bg-primary text-primary-foreground'
                                    "
                                >
                                    {{ part(a.starts_at, { month: 'short' }) }}
                                </div>
                                <div
                                    class="pt-1 text-2xl leading-tight font-semibold"
                                >
                                    {{ part(a.starts_at, { day: 'numeric' }) }}
                                </div>
                                <div class="pb-1 text-xs text-muted-foreground">
                                    {{
                                        part(a.starts_at, { weekday: 'short' })
                                    }}
                                </div>
                            </div>

                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex flex-wrap items-start justify-between gap-2"
                                >
                                    <div class="min-w-0">
                                        <div class="font-semibold">
                                            {{ a.name || 'Unknown' }}
                                            <span
                                                v-if="a.company"
                                                class="text-sm font-normal text-muted-foreground"
                                                >· {{ a.company }}</span
                                            >
                                        </div>
                                        <div
                                            class="text-sm font-medium text-primary"
                                        >
                                            {{
                                                part(a.starts_at, {
                                                    hour: 'numeric',
                                                    minute: '2-digit',
                                                })
                                            }}
                                        </div>
                                    </div>
                                    <StatusPill
                                        :tone="
                                            a.status === 'confirmed'
                                                ? 'green'
                                                : 'amber'
                                        "
                                    >
                                        {{
                                            a.status === 'confirmed'
                                                ? 'Confirmed on calendar'
                                                : 'Needs confirming'
                                        }}
                                    </StatusPill>
                                </div>

                                <div
                                    class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
                                >
                                    <a
                                        v-if="a.phone"
                                        :href="`tel:${a.phone}`"
                                        class="inline-flex items-center gap-1.5 hover:text-primary"
                                        ><Phone class="size-3.5" />
                                        {{ a.phone }}</a
                                    >
                                    <a
                                        v-if="a.email"
                                        :href="`mailto:${a.email}`"
                                        class="inline-flex min-w-0 items-center gap-1.5 break-all hover:text-primary"
                                        ><Mail class="size-3.5 shrink-0" />
                                        {{ a.email }}</a
                                    >
                                    <InterestMeter
                                        v-if="a.interest_score !== null"
                                        :score="a.interest_score"
                                    />
                                </div>

                                <p
                                    v-if="a.summary"
                                    class="mt-2 text-sm text-muted-foreground"
                                >
                                    {{ a.summary }}
                                </p>

                                <Button
                                    v-if="a.meeting_url"
                                    as-child
                                    size="sm"
                                    class="mt-3"
                                    :variant="g.past ? 'outline' : 'default'"
                                >
                                    <a
                                        :href="a.meeting_url"
                                        target="_blank"
                                        rel="noopener"
                                        ><Video class="size-4" />
                                        {{
                                            g.past
                                                ? 'Meeting link'
                                                : 'Join meeting'
                                        }}</a
                                    >
                                </Button>
                            </div>
                        </article>
                    </div>
                </section>
            </template>
        </template>
    </div>
</template>
