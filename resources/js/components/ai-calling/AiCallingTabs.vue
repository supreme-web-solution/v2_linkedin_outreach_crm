<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Bot, Calendar, Coins, History, LayoutDashboard, Megaphone, ScrollText } from '@lucide/vue';
import { computed } from 'vue';
import FlashBanner from '@/components/ui/FlashBanner.vue';

const page = usePage();
const tabs = [
    { title: 'Overview', href: '/ai-calling', icon: LayoutDashboard },
    { title: 'Voice Agents', href: '/ai-calling/agents', icon: Bot },
    { title: 'Campaigns', href: '/ai-calling/campaigns', icon: Megaphone },
    { title: 'Appointments', href: '/ai-calling/appointments', icon: Calendar },
    { title: 'Call History', href: '/ai-calling/history', icon: History },
    { title: 'Credits', href: '/ai-calling/credits', icon: Coins },
    { title: 'Activity', href: '/ai-calling/activity', icon: ScrollText },
];
const path = computed(() => page.url.split('?')[0]);
</script>

<template>
    <nav class="mb-4 flex flex-wrap gap-1 rounded-xl border border-border bg-card p-1 shadow-sm">
        <Link
            v-for="t in tabs"
            :key="t.href"
            :href="t.href"
            class="flex shrink-0 items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
            :class="path === t.href ? 'bg-primary/10 text-primary shadow-sm ring-1 ring-primary/15' : 'text-foreground/70 hover:bg-muted hover:text-foreground'"
        >
            <component :is="t.icon" class="size-4" />
            {{ t.title }}
        </Link>
    </nav>
    <FlashBanner />
</template>
