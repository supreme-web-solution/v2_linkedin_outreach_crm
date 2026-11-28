<script setup lang="ts">
import type { Component } from 'vue';

const props = withDefaults(
    defineProps<{
        icon: Component;
        label: string;
        value: string | number;
        hint?: string;
        tone?: 'blue' | 'violet' | 'emerald' | 'amber' | 'rose' | 'sky';
    }>(),
    { tone: 'blue', hint: undefined },
);

const tones = {
    blue: {
        glow: 'from-blue-500/15',
        icon: 'bg-blue-500/10 text-blue-600 dark:text-blue-300',
    },
    violet: {
        glow: 'from-violet-500/15',
        icon: 'bg-violet-500/10 text-violet-600 dark:text-violet-300',
    },
    emerald: {
        glow: 'from-emerald-500/15',
        icon: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-300',
    },
    amber: {
        glow: 'from-amber-500/15',
        icon: 'bg-amber-500/10 text-amber-600 dark:text-amber-300',
    },
    rose: {
        glow: 'from-rose-500/15',
        icon: 'bg-rose-500/10 text-rose-600 dark:text-rose-300',
    },
    sky: {
        glow: 'from-sky-500/15',
        icon: 'bg-sky-500/10 text-sky-600 dark:text-sky-300',
    },
};
</script>

<template>
    <div
        class="relative overflow-hidden rounded-2xl border bg-card p-4 shadow-sm transition duration-200 hover:-translate-y-0.5 hover:shadow-md"
    >
        <div
            class="pointer-events-none absolute inset-x-0 top-0 h-16 bg-gradient-to-b to-transparent"
            :class="tones[props.tone].glow"
        />
        <div class="relative flex items-center gap-3">
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-xl"
                :class="tones[props.tone].icon"
            >
                <component :is="icon" class="size-5" />
            </span>
            <div class="min-w-0">
                <div class="truncate text-xs font-medium text-muted-foreground">
                    {{ label }}
                </div>
                <div class="text-2xl leading-tight font-semibold">
                    {{ value }}
                </div>
            </div>
        </div>
        <div v-if="hint" class="relative mt-2 text-xs text-muted-foreground">
            {{ hint }}
        </div>
    </div>
</template>
