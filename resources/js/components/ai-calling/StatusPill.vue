<script setup lang="ts">
const props = withDefaults(
    defineProps<{
        tone?: 'green' | 'amber' | 'red' | 'blue' | 'grey';
        pulse?: boolean;
    }>(),
    { tone: 'grey', pulse: false },
);

const tones = {
    green: [
        'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        'bg-emerald-500',
    ],
    amber: [
        'bg-amber-500/10 text-amber-700 dark:text-amber-300',
        'bg-amber-500',
    ],
    red: ['bg-rose-500/10 text-rose-700 dark:text-rose-300', 'bg-rose-500'],
    blue: ['bg-blue-500/10 text-blue-700 dark:text-blue-300', 'bg-blue-500'],
    grey: ['bg-muted text-muted-foreground', 'bg-muted-foreground/60'],
};
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium whitespace-nowrap"
        :class="tones[props.tone][0]"
    >
        <span
            class="size-2 rounded-full"
            :class="[
                tones[props.tone][1],
                { 'motion-safe:animate-pulse': pulse },
            ]"
        />
        <slot />
    </span>
</template>
