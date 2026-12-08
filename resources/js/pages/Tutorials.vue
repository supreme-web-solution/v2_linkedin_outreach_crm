<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ExternalLink, PlayCircle } from '@lucide/vue';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Tutorials', href: '/tutorials' }],
    },
});

interface Tutorial {
    link: string;
    label: string;
    featured?: boolean;
}

// Add each video as { link, label }; set featured: true on the one to watch first.
const tutorials: Tutorial[] = [
    { link: 'https://drive.google.com/file/d/1h2V5mVeiI-M5emWsR27DmJ8KtE9xLX60/view', label: 'Introduction, Extension and Integrations', featured: true },
    { link: 'https://drive.google.com/file/d/1ekN9rS2JbmTH4FjGcQhR2GdWXzyF3Jhe/view', label: 'Outreach, Inbox and Auto-Responses' },
    { link: 'https://drive.google.com/file/d/1Eh5HZBa4KBIrw_-V5E6WFOqphe0ITKOu/view', label: 'Calendar, Analytics, Leads and Competitor Followers' },
    { link: 'https://drive.google.com/file/d/1vJFHluiPZAgZX1SW5c2gG66vldX6p3vh/view', label: 'AI Content Creation' },
    { link: 'https://drive.google.com/file/d/1Cn_pttnM_xaZ3mvhUXDRuSK10iHlSY2I/view', label: 'Call Manager' },
    { link: 'https://drive.google.com/file/d/1JP_7oKyM2XOKRjHOuO-fzFwGXG0niHPi/view', label: 'AI Calling' },
];
</script>

<template>
    <Head title="Tutorials" />

    <div class="flex flex-col gap-6 p-4">
        <div>
            <h1 class="text-xl font-semibold text-foreground">Tutorials</h1>
            <p class="text-sm text-muted-foreground">
                Step-by-step walkthroughs to get the most out of {{ $page.props.name }}.
            </p>
        </div>

        <p v-if="tutorials.length === 0" class="rounded-xl border border-border bg-card px-4 py-12 text-center text-sm text-muted-foreground">
            New video tutorials are coming soon.
        </p>

        <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <a
                v-for="tutorial in tutorials"
                :key="tutorial.link"
                :href="tutorial.link"
                target="_blank"
                rel="noopener noreferrer"
                class="group flex flex-col overflow-hidden rounded-xl border border-border bg-card shadow-sm transition hover:border-primary/50 hover:shadow-md"
                :class="{ 'sm:col-span-2 lg:col-span-3': tutorial.featured }"
            >
                <div
                    class="relative flex aspect-video items-center justify-center bg-gradient-to-br from-primary/15 via-primary/5 to-transparent"
                >
                    <PlayCircle
                        class="h-14 w-14 text-primary/70 transition group-hover:scale-110 group-hover:text-primary"
                    />
                    <span
                        v-if="tutorial.featured"
                        class="absolute left-3 top-3 rounded-full bg-primary px-2.5 py-1 text-xs font-semibold text-primary-foreground"
                    >
                        Start here
                    </span>
                </div>
                <div class="flex items-center justify-between gap-2 px-4 py-3">
                    <p class="text-sm font-medium text-foreground">{{ tutorial.label }}</p>
                    <ExternalLink class="h-4 w-4 shrink-0 text-muted-foreground" />
                </div>
            </a>
        </div>
    </div>
</template>
