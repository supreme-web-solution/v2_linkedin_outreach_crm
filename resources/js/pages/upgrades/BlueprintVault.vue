<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { BookOpen } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Campaign Blueprint Vault' }] },
});
</script>

<template>
    <Head title="Campaign Blueprint Vault" />

    <BonusPageShell title="Campaign Blueprint Vault" badge="Unlocked" :icon="BookOpen">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
