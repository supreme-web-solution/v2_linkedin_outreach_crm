<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ score: number }>();

const colour = computed(() =>
    props.score >= 70
        ? 'bg-emerald-500'
        : props.score >= 40
          ? 'bg-amber-500'
          : 'bg-muted-foreground/50',
);
</script>

<template>
    <span
        class="inline-flex items-center gap-2"
        :title="`Interest ${score} out of 100`"
    >
        <span
            class="h-1.5 w-16 overflow-hidden rounded-full bg-muted"
            aria-hidden="true"
        >
            <span
                class="block h-full rounded-full"
                :class="colour"
                :style="{ width: `${Math.min(100, Math.max(0, score))}%` }"
            />
        </span>
        <span class="text-xs font-medium tabular-nums"
            >{{ score }}<span class="text-muted-foreground">/100</span></span
        >
    </span>
</template>
