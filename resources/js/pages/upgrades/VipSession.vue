<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Rocket } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'VIP Campaign Activation Session' }] },
});
</script>

<template>
    <Head title="VIP Campaign Activation Session" />

    <BonusPageShell title="VIP Campaign Activation Session" badge="Unlocked" :icon="Rocket">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
