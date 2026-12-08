<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Tutorials', href: '/tutorials' }],
    },
});

interface Tutorial {
    /** The id in a shared Google Drive link: drive.google.com/file/d/<id>/view */
    id: string;
    title: string;
    summary: string;
}

// Shown in this order; the first one is open when the page loads.
const tutorials: Tutorial[] = [
    {
        id: '1h2V5mVeiI-M5emWsR27DmJ8KtE9xLX60',
        title: 'Introduction, Extension and Integrations',
        summary: 'Get started, set up the browser extension and connect your accounts.',
    },
    {
        id: '1ekN9rS2JbmTH4FjGcQhR2GdWXzyF3Jhe',
        title: 'Outreach, Inbox and Auto-Responses',
        summary: 'Reach out to leads, handle replies and set up automatic responses.',
    },
    {
        id: '1Eh5HZBa4KBIrw_-V5E6WFOqphe0ITKOu',
        title: 'Calendar, Analytics, Leads and Competitor Followers',
        summary: 'Plan your calendar, read your numbers and find new leads.',
    },
    {
        id: '1vJFHluiPZAgZX1SW5c2gG66vldX6p3vh',
        title: 'AI Content Creation',
        summary: 'Create posts and content with AI.',
    },
    {
        id: '1Cn_pttnM_xaZ3mvhUXDRuSK10iHlSY2I',
        title: 'Call Manager',
        summary: 'Book, track and manage your calls.',
    },
    {
        id: '1JP_7oKyM2XOKRjHOuO-fzFwGXG0niHPi',
        title: 'AI Calling',
        summary: 'Set up voice agents and calling campaigns.',
    },
];

const activeIndex = ref(0);
const active = computed(() => tutorials[activeIndex.value]);
</script>

<template>
    <Head title="Tutorials" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight text-foreground">Tutorials</h1>
            <p class="mt-1 text-sm text-muted-foreground">
                Short videos to get the most out of {{ $page.props.name }}.
            </p>
        </div>

        <div class="grid items-start gap-5 lg:grid-cols-[20rem_minmax(0,1fr)]">
            <ol class="order-2 flex flex-col gap-1 rounded-2xl border border-border bg-card p-2 shadow-sm lg:order-1">
                <li v-for="(tutorial, index) in tutorials" :key="tutorial.id">
                    <button
                        type="button"
                        class="flex w-full cursor-pointer items-start gap-3 rounded-xl p-3 text-left transition-colors"
                        :class="index === activeIndex ? 'bg-primary/10' : 'hover:bg-muted/60'"
                        :aria-current="index === activeIndex ? 'true' : undefined"
                        @click="activeIndex = index"
                    >
                        <span
                            class="flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                            :class="index === activeIndex ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'"
                        >
                            {{ index + 1 }}
                        </span>
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-foreground">{{ tutorial.title }}</span>
                            <span class="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{{ tutorial.summary }}</span>
                        </span>
                    </button>
                </li>
            </ol>

            <section class="order-1 overflow-hidden rounded-2xl border border-border bg-card shadow-sm lg:sticky lg:top-4 lg:order-2">
                <div class="p-4 sm:p-5">
                    <p class="text-xs font-semibold uppercase tracking-wide text-primary">
                        Video {{ activeIndex + 1 }} of {{ tutorials.length }}
                    </p>
                    <h2 class="mt-1 text-lg font-semibold text-foreground">{{ active.title }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">{{ active.summary }}</p>
                </div>
                <!-- Keyed so choosing another video stops the one playing. -->
                <iframe
                    :key="active.id"
                    :src="`https://drive.google.com/file/d/${active.id}/preview`"
                    :title="active.title"
                    class="block aspect-video w-full border-0 bg-black"
                    allow="autoplay; fullscreen"
                    allowfullscreen
                />
            </section>
        </div>
    </div>
</template>
