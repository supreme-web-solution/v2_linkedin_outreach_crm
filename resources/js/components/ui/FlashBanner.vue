<script setup lang="ts">
/** Shows the success or error message the server returned after an action. */
import { usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck } from '@lucide/vue';
import { computed } from 'vue';

const page = usePage();
const flash = computed(() => (page.props.flash ?? {}) as { success?: string | null; error?: string | null });
</script>

<template>
    <div
        v-if="flash.error"
        role="alert"
        class="mb-4 flex items-start gap-2 rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300"
    >
        <CircleAlert class="mt-0.5 size-4 shrink-0" />
        <span>{{ flash.error }}</span>
    </div>
    <div
        v-else-if="flash.success"
        role="status"
        class="mb-4 flex items-start gap-2 rounded-xl border border-green-300 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950/40 dark:text-green-300"
    >
        <CircleCheck class="mt-0.5 size-4 shrink-0" />
        <span>{{ flash.success }}</span>
    </div>
</template>
