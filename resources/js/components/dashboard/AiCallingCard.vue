<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, CalendarCheck, Phone, PhoneOff, UserCheck } from '@lucide/vue';
import { computed, ref } from 'vue';

export type AiCallingSummary = {
    calls: number;
    answered: number;
    qualified: number;
    appointments: number;
    opt_outs: number;
    credits: number;
    low_credits: boolean;
    unlimited: boolean;
    in_progress: number;
    daily: Array<{ date: string; calls: number; answered: number }>;
};

const props = defineProps<{ summary: AiCallingSummary }>();

const answerRate = computed(() =>
    props.summary.calls > 0 ? Math.round((props.summary.answered / props.summary.calls) * 100) : 0,
);

// Ring geometry: a circle of radius 42 in a 100×100 box.
const circumference = 2 * Math.PI * 42;
const ringLength = computed(() => (answerRate.value / 100) * circumference);

/** Top of the y axis: an even number, so the middle gridline is a whole number too. */
const axisMax = computed(() => {
    const peak = Math.max(0, ...props.summary.daily.map((d) => d.calls));
    if (peak <= 4) return 4;
    const step = 10 ** Math.floor(Math.log10(peak));
    const nice = [1, 2, 4, 6, 8, 10].find((n) => n * step >= peak) ?? 10;
    const top = nice * step;
    return top % 2 === 0 ? top : top + 1;
});

// The server sends calendar dates; read them as such so the browser's time zone cannot shift the day.
const dayFormat = (date: string, options: Intl.DateTimeFormatOptions) =>
    new Intl.DateTimeFormat(undefined, { ...options, timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));

const bars = computed(() =>
    props.summary.daily.map((d) => ({
        ...d,
        missed: Math.max(0, d.calls - d.answered),
        short: dayFormat(d.date, { weekday: 'short' }),
        long: dayFormat(d.date, { weekday: 'long', month: 'short', day: 'numeric' }),
        answeredHeight: (d.answered / axisMax.value) * 100,
        missedHeight: (Math.max(0, d.calls - d.answered) / axisMax.value) * 100,
    })),
);

const active = ref<number | null>(null);

const outcomes = computed(() => [
    { label: 'Qualified', value: props.summary.qualified, icon: UserCheck, tone: 'bg-violet-500/10 text-violet-600 dark:text-violet-300' },
    { label: 'Appointments', value: props.summary.appointments, icon: CalendarCheck, tone: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-300' },
    { label: 'Opt-outs', value: props.summary.opt_outs, icon: PhoneOff, tone: 'bg-rose-500/10 text-rose-600 dark:text-rose-300' },
]);
</script>

<template>
    <section class="relative flex h-full min-w-0 flex-col overflow-hidden rounded-3xl border border-border/60 bg-card p-4 shadow-sm sm:p-6">
        <div class="pointer-events-none absolute -top-24 -right-16 size-56 rounded-full bg-blue-400/15 blur-3xl dark:bg-blue-500/10" />

        <header class="relative flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-blue-500 to-indigo-600 text-white shadow-md ring-4 shadow-blue-600/20 ring-blue-500/10">
                    <Phone class="size-5" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-base font-semibold text-foreground">AI Calling</h2>
                    <p class="text-xs text-muted-foreground">
                        Last 7 days ·
                        <span :class="summary.low_credits ? 'font-medium text-red-600 dark:text-red-400' : ''">
                            {{ summary.unlimited ? 'Unlimited credits' : `${summary.credits.toLocaleString()} credits` }}
                        </span>
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <span
                    v-if="summary.in_progress > 0"
                    class="inline-flex h-8 items-center gap-1.5 rounded-full bg-green-500/10 px-3 text-xs font-medium text-green-700 dark:text-green-300"
                >
                    <span class="size-2 animate-pulse rounded-full bg-green-500" />
                    {{ summary.in_progress }} on a call now
                </span>
                <Link
                    href="/ai-calling"
                    class="inline-flex h-8 items-center gap-1.5 rounded-full bg-blue-600 px-3.5 text-xs font-semibold text-white shadow-sm transition hover:bg-blue-700"
                >
                    Open
                    <ArrowRight class="size-3.5" />
                </Link>
            </div>
        </header>

        <div class="relative mt-5 flex flex-wrap items-center gap-x-6 gap-y-4 rounded-2xl border border-border/60 bg-muted/30 p-4">
            <div class="relative size-24 shrink-0" role="img" :aria-label="`${answerRate}% of calls answered`">
                <svg viewBox="0 0 100 100" class="size-full -rotate-90">
                    <circle cx="50" cy="50" r="42" fill="none" stroke-width="10" class="stroke-[#2a78d6]/15 dark:stroke-[#3987e5]/20" />
                    <circle
                        v-if="answerRate > 0"
                        cx="50"
                        cy="50"
                        r="42"
                        fill="none"
                        stroke-width="10"
                        stroke-linecap="round"
                        class="stroke-[#2a78d6] transition-[stroke-dasharray] duration-700 dark:stroke-[#3987e5]"
                        :stroke-dasharray="`${ringLength} ${circumference}`"
                    />
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                    <span class="text-xl font-semibold text-foreground">{{ answerRate }}%</span>
                    <span class="text-[10px] text-muted-foreground">answered</span>
                </div>
            </div>
            <dl class="flex flex-1 gap-8">
                <div class="flex flex-col-reverse">
                    <dt class="text-xs text-muted-foreground">Calls</dt>
                    <dd class="text-3xl font-semibold tracking-tight text-foreground">{{ summary.calls.toLocaleString() }}</dd>
                </div>
                <div class="flex flex-col-reverse">
                    <dt class="text-xs text-muted-foreground">Answered</dt>
                    <dd class="text-3xl font-semibold tracking-tight text-foreground">{{ summary.answered.toLocaleString() }}</dd>
                </div>
            </dl>
        </div>

        <figure class="relative mt-4 flex flex-1 flex-col">
            <figcaption class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs font-medium text-foreground">Calls per day</span>
                <span class="flex items-center gap-3 text-[11px] text-muted-foreground">
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-[#2a78d6] dark:bg-[#3987e5]" />Answered</span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-slate-300 dark:bg-slate-600" />Not connected</span>
                </span>
            </figcaption>

            <div class="mt-3 flex min-h-36 flex-1 gap-2" aria-hidden="true">
                <div class="flex flex-col justify-between pb-5 text-right text-[10px] leading-none tabular-nums text-muted-foreground">
                    <span>{{ axisMax }}</span>
                    <span>{{ axisMax / 2 }}</span>
                    <span>0</span>
                </div>
                <div class="relative min-w-0 flex-1">
                    <div class="pointer-events-none absolute inset-x-0 top-1 bottom-6 flex flex-col justify-between">
                        <div class="h-px bg-border/60" />
                        <div class="h-px bg-border/60" />
                        <div class="h-px bg-border" />
                    </div>
                    <div class="absolute inset-0 flex">
                        <div
                            v-for="(bar, index) in bars"
                            :key="bar.date"
                            class="relative flex min-w-0 flex-1 flex-col"
                            @mouseenter="active = index"
                            @mouseleave="active = null"
                        >
                            <div class="mt-1 mb-[3px] flex flex-1 flex-col items-center justify-end rounded-lg transition-colors" :class="active === index ? 'bg-muted/60' : ''">
                                <div
                                    v-if="bar.missed > 0"
                                    class="w-full max-w-6 rounded-t bg-slate-300 dark:bg-slate-600"
                                    :class="bar.answered > 0 ? 'mb-0.5' : ''"
                                    :style="{ height: `${bar.missedHeight}%` }"
                                />
                                <div
                                    v-if="bar.answered > 0"
                                    class="w-full max-w-6 bg-[#2a78d6] dark:bg-[#3987e5]"
                                    :class="bar.missed > 0 ? '' : 'rounded-t'"
                                    :style="{ height: `${bar.answeredHeight}%` }"
                                />
                            </div>
                            <span class="h-[21px] truncate pt-1.5 text-center text-[10px] leading-none text-muted-foreground">{{ bar.short }}</span>

                            <div
                                v-if="active === index"
                                class="pointer-events-none absolute top-0 z-10 w-max rounded-xl border border-border bg-popover px-3 py-2 text-[11px] text-popover-foreground shadow-lg"
                                :class="index === 0 ? 'left-0' : index === bars.length - 1 ? 'right-0' : 'left-1/2 -translate-x-1/2'"
                            >
                                <p class="font-semibold">{{ bar.long }}</p>
                                <p class="mt-0.5 text-muted-foreground">{{ bar.calls }} call{{ bar.calls === 1 ? '' : 's' }}</p>
                                <p class="text-muted-foreground">{{ bar.answered }} answered · {{ bar.missed }} not connected</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <table class="sr-only">
                <caption>Calls per day over the last 7 days</caption>
                <thead>
                    <tr><th>Day</th><th>Calls</th><th>Answered</th></tr>
                </thead>
                <tbody>
                    <tr v-for="bar in bars" :key="bar.date">
                        <th>{{ bar.long }}</th>
                        <td>{{ bar.calls }}</td>
                        <td>{{ bar.answered }}</td>
                    </tr>
                </tbody>
            </table>
        </figure>

        <dl class="relative mt-4 grid grid-cols-3 gap-2 sm:gap-3">
            <div v-for="item in outcomes" :key="item.label" class="flex min-w-0 items-center gap-2.5 rounded-2xl border border-border/60 p-2.5 sm:p-3">
                <div class="hidden size-9 shrink-0 items-center justify-center rounded-xl sm:flex" :class="item.tone">
                    <component :is="item.icon" class="size-4" />
                </div>
                <div class="flex min-w-0 flex-col-reverse">
                    <dt class="truncate text-[11px] text-muted-foreground">{{ item.label }}</dt>
                    <dd class="text-lg leading-tight font-semibold text-foreground">{{ item.value.toLocaleString() }}</dd>
                </div>
            </div>
        </dl>
    </section>
</template>
