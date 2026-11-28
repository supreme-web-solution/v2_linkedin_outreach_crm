<script setup lang="ts">
import { Check, PhoneIncoming, UserCheck } from '@lucide/vue';

/** How the chosen people agreed to be called. Nothing is chosen for the user. */
const status = defineModel<string>('status', { required: true });
const evidence = defineModel<string>('evidence', { required: true });
const confirmed = defineModel<boolean>('confirmed', { required: true });

const choices = [
    { value: 'opted_in', label: 'They signed up for calls', icon: UserCheck },
    {
        value: 'callback_requested',
        label: 'They asked for a call back',
        icon: PhoneIncoming,
    },
];
</script>

<template>
    <fieldset class="space-y-3 rounded-xl border bg-muted/30 p-4">
        <legend class="sr-only">Permission to call</legend>
        <div>
            <div id="consent-how" class="text-sm font-semibold">
                How did they agree to be called?
            </div>
            <p class="text-xs text-muted-foreground">
                Having someone’s number is not permission. Only add people who
                said yes.
            </p>
        </div>
        <div
            role="radiogroup"
            aria-labelledby="consent-how"
            class="flex flex-wrap gap-2"
        >
            <button
                v-for="c in choices"
                :key="c.value"
                type="button"
                role="radio"
                :aria-checked="status === c.value"
                class="inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-sm font-medium transition"
                :class="
                    status === c.value
                        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                        : 'bg-background text-foreground/70 hover:border-primary/40 hover:text-foreground'
                "
                @click="status = c.value"
            >
                <component :is="c.icon" class="size-4" /> {{ c.label }}
            </button>
        </div>
        <input
            v-model="evidence"
            type="text"
            maxlength="500"
            aria-label="When and how they agreed"
            placeholder="When and how? e.g. Website form, March 2026"
            class="h-10 w-full rounded-lg border bg-background px-3 text-sm transition outline-none focus:border-primary focus:ring-2 focus:ring-primary/20"
            @keydown.enter.prevent
        />
        <button
            type="button"
            role="checkbox"
            :aria-checked="confirmed"
            class="flex items-start gap-2.5 text-left text-sm"
            @click="confirmed = !confirmed"
        >
            <span
                class="mt-0.5 flex size-4.5 shrink-0 items-center justify-center rounded border-2 transition"
                :class="
                    confirmed
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-primary/50 bg-background'
                "
            >
                <Check v-if="confirmed" class="size-3" />
            </span>
            I confirm these people agreed to receive AI calls from us.
        </button>
    </fieldset>
</template>
