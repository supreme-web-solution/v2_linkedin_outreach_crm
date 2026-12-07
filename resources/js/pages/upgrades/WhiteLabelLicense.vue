<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { BadgeCheck } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'White-Label Enterprise License' }] },
});
</script>

<template>
    <Head title="White-Label Enterprise License" />

    <BonusPageShell title="White-Label Enterprise License" badge="Unlocked" :icon="BadgeCheck">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
