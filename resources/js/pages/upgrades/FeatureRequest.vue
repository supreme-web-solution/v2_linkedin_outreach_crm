<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { MessageSquarePlus } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'New Feature Request Privilege' }] },
});
</script>

<template>
    <Head title="New Feature Request Privilege" />

    <BonusPageShell title="New Feature Request Privilege" badge="Unlocked" :icon="MessageSquarePlus">
        <p class="text-sm text-muted-foreground">Your content will appear here shortly.</p>
    </BonusPageShell>
</template>
