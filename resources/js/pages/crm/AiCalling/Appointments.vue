<script setup lang="ts">
import EmptyState from '@/components/ui/EmptyState.vue';
import { Head } from '@inertiajs/vue3';
import { CalendarCheck } from '@lucide/vue';
import AiCallingTabs from '@/components/ai-calling/AiCallingTabs.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling', href: '/ai-calling' },
            { title: 'Appointments', href: '/ai-calling/appointments' },
        ],
    },
});

interface Row {
    id: number;
    name: string | null;
    company: string | null;
    phone: string | null;
    email: string | null;
    starts_at: string;
    status: string;
    meeting_url: string | null;
    summary: string | null;
    interest_score: number | null;
}

defineProps<{ appointments: Row[] }>();

const when = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
</script>

<template>
    <Head title="AI Appointments" />
    <div class="mx-auto max-w-6xl p-4 md:p-6">
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold"><CalendarCheck class="size-6" /> Appointments</h1>
        <AiCallingTabs />

        <EmptyState v-if="!appointments.length" :icon="CalendarCheck" title="No appointments yet" description="When your voice agent books a meeting it appears here and on your calendar." />

        <div class="space-y-2">
            <div v-for="a in appointments" :key="a.id" class="rounded-lg border bg-card p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <div class="font-medium">{{ a.name || 'Unknown' }} <span v-if="a.company" class="text-sm font-normal text-muted-foreground">· {{ a.company }}</span></div>
                        <div class="text-xs text-muted-foreground">{{ a.phone }} <span v-if="a.email">· {{ a.email }}</span></div>
                    </div>
                    <div class="text-right">
                        <div class="text-sm font-medium">{{ when(a.starts_at) }}</div>
                        <span class="rounded-full px-2 py-0.5 text-xs" :class="a.status === 'confirmed' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700'">
                            {{ a.status === 'confirmed' ? 'confirmed on calendar' : 'needs confirming' }}
                        </span>
                    </div>
                </div>
                <p v-if="a.summary" class="mt-2 text-sm text-muted-foreground">{{ a.summary }}</p>
                <a v-if="a.meeting_url" :href="a.meeting_url" target="_blank" rel="noopener" class="mt-2 inline-block text-xs text-primary">Meeting link</a>
            </div>
        </div>
    </div>
</template>
