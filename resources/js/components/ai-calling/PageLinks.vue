<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{
    links: { url: string | null; label: string; active: boolean }[];
    /** For a list further down a page, so changing page does not jump to the top. */
    preserveScroll?: boolean;
}>();
</script>

<template>
    <!-- A single page still comes with "previous", "1" and "next", so only show real choices. -->
    <nav
        v-if="links.length > 3"
        aria-label="Pages"
        class="mt-5 flex flex-wrap justify-center gap-1.5"
    >
        <template v-for="l in links" :key="l.label">
            <Link
                v-if="l.url"
                :href="l.url"
                :preserve-scroll="preserveScroll"
                :aria-current="l.active ? 'page' : undefined"
                class="min-w-9 rounded-lg border px-3 py-1.5 text-center text-sm font-medium transition"
                :class="
                    l.active
                        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                        : 'bg-card hover:border-primary/40 hover:bg-muted'
                "
                ><span v-html="l.label"
            /></Link>
            <!-- The gap in a long run of pages. -->
            <span
                v-else-if="l.label === '...'"
                class="px-1.5 py-1.5 text-sm text-muted-foreground"
                >…</span
            >
        </template>
    </nav>
</template>
