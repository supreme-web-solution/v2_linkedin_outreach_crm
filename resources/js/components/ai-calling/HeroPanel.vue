<script setup lang="ts">
import { voiceAvatar, voicePersonas } from '@/lib/voiceAgents';

defineProps<{ title: string; text?: string; eyebrow?: string }>();

const faces = Object.keys(voicePersonas);
</script>

<template>
    <section
        class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-slate-900 via-slate-900 to-blue-950 p-6 text-white shadow-lg"
    >
        <div
            class="pointer-events-none absolute -top-20 -right-10 size-64 rounded-full bg-blue-500/25 blur-3xl"
        />
        <div
            class="pointer-events-none absolute -bottom-24 left-1/4 size-56 rounded-full bg-violet-500/20 blur-3xl"
        />
        <div class="relative flex flex-col gap-5 md:flex-row md:items-center">
            <div class="flex shrink-0 -space-x-4" aria-hidden="true">
                <img
                    v-for="(face, i) in faces"
                    :key="face"
                    :src="voiceAvatar(face)"
                    alt=""
                    class="size-16 rounded-full object-cover shadow-lg ring-4 ring-slate-900"
                    :style="{ zIndex: faces.length - i }"
                />
            </div>
            <div class="min-w-0 flex-1">
                <div
                    v-if="eyebrow"
                    class="mb-1 text-xs font-medium tracking-wide text-blue-300 uppercase"
                >
                    {{ eyebrow }}
                </div>
                <h2 class="text-xl font-semibold">{{ title }}</h2>
                <p v-if="text" class="mt-1 text-sm text-white/70">{{ text }}</p>
                <slot />
            </div>
            <div
                v-if="$slots.actions"
                class="flex shrink-0 flex-wrap items-center gap-3"
            >
                <slot name="actions" />
            </div>
        </div>
    </section>
</template>
