<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Briefcase } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'DFY Agency Accelerator' }] },
});
</script>

<template>
    <Head title="DFY Agency Accelerator" />

    <BonusPageShell title="DFY Agency Accelerator" badge="Unlocked" :icon="Briefcase">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
