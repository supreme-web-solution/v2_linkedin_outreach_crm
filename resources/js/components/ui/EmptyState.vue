<script setup lang="ts">
import type { Component } from 'vue';

defineProps<{
    icon: Component;
    title: string;
    description?: string;
}>();
</script>

<template>
    <div class="flex flex-col items-center gap-3 rounded-xl border border-border bg-card px-6 py-12 text-center shadow-sm">
        <div class="flex size-14 items-center justify-center rounded-2xl border border-border bg-white shadow-sm dark:bg-muted">
            <component :is="icon" class="size-7 text-primary" />
        </div>
        <div class="max-w-md">
            <p class="text-base font-semibold text-foreground">{{ title }}</p>
            <p v-if="description" class="mt-1 text-sm text-muted-foreground">{{ description }}</p>
        </div>
        <div v-if="$slots.default" class="mt-1 flex flex-wrap items-center justify-center gap-2">
            <slot />
        </div>
    </div>
</template>
