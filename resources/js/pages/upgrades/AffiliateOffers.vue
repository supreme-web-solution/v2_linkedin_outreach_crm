<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Gift } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: '30 Proven Affiliate Offers' }] },
});
</script>

<template>
    <Head title="30 Proven Affiliate Offers" />

    <BonusPageShell title="30 Proven Affiliate Offers" badge="Unlocked" :icon="Gift">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
