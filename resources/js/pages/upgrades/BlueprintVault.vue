<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { BookOpen, Download } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

// Comes from the server, so the link is only sent to accounts that may open this page.
defineProps<{ downloadUrl: string }>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Campaign Blueprint Vault' }] },
});
</script>

<template>
    <Head title="Campaign Blueprint Vault" />

    <BonusPageShell
        title="Here Are The 12 Campaign Blueprints + Implementation Assets"
        subtitle="The package contains an editable Word playbook, an Excel campaign tracker, and a README guide."
        badge="Campaign Blueprint Vault"
        :icon="BookOpen"
    >
        <a
            :href="downloadUrl"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-primary-foreground shadow-sm transition-colors hover:bg-primary/90 sm:w-auto"
        >
            <Download class="size-4" /> Click here to download now
        </a>
        <p class="mt-2 text-xs text-muted-foreground">56.9 KB file on MEGA</p>
    </BonusPageShell>
</template>
