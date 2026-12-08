<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Feature requests', href: '/admin/feature-requests' }] },
});

defineProps<{
    requests: {
        data: { id: number; type: string; title: string; details: string; name: string | null; email: string | null; createdAt: string | null }[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
</script>

<template>
    <Head title="Feature requests" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4 p-4 md:p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">Feature requests</h1>
            <p class="mt-1 text-sm text-muted-foreground">{{ requests.total }} sent by customers, newest first.</p>
        </div>

        <p v-if="requests.data.length === 0" class="rounded-xl border border-border bg-card px-4 py-12 text-center text-sm text-muted-foreground">
            No requests yet.
        </p>

        <article v-for="item in requests.data" :key="item.id" class="rounded-xl border border-border bg-card p-4 shadow-sm">
            <div class="flex flex-wrap items-center gap-2">
                <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary">{{ item.type }}</span>
                <span class="text-xs text-muted-foreground">{{ item.createdAt?.slice(0, 10) }}</span>
            </div>
            <h2 class="mt-2 text-sm font-semibold break-words">{{ item.title }}</h2>
            <p class="mt-1 text-sm whitespace-pre-line break-words text-muted-foreground">{{ item.details }}</p>
            <p class="mt-3 text-xs text-muted-foreground">
                {{ item.name }} ·
                <a :href="`mailto:${item.email}`" class="underline underline-offset-2">{{ item.email }}</a>
            </p>
        </article>

        <div class="flex gap-2">
            <Link v-if="requests.prev_page_url" :href="requests.prev_page_url" class="rounded-lg border border-border px-3 py-1.5 text-xs font-medium hover:bg-muted">Previous</Link>
            <Link v-if="requests.next_page_url" :href="requests.next_page_url" class="rounded-lg border border-border px-3 py-1.5 text-xs font-medium hover:bg-muted">Next</Link>
        </div>
    </div>
</template>
