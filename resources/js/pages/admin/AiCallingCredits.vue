<script setup lang="ts">
import FlashBanner from '@/components/ui/FlashBanner.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Coins } from '@lucide/vue';
import { ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'AI Calling credits', href: '/admin/ai-calling-credits' },
        ],
    },
});

const props = defineProps<{
    orgs: { id: number; name: string; emails: string[]; balance: number }[];
    recent: { id: number; organization: string | null; credits: number; description: string | null; at: string | null }[];
    q: string;
}>();

const search = ref(props.q);
const form = useForm({ organization_id: null as number | null, credits: '' as string | number, note: '' });

function find() {
    router.get('/admin/ai-calling-credits', search.value ? { q: search.value } : {}, { preserveState: true });
}
function grant() {
    form.post('/admin/ai-calling-credits', {
        preserveScroll: true,
        onSuccess: () => form.reset('credits', 'note'),
    });
}
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
</script>

<template>
    <Head title="AI Calling credits" />
    <div class="mx-auto max-w-4xl p-4 md:p-6">
        <FlashBanner />
        <h1 class="mb-4 flex items-center gap-2 text-2xl font-semibold"><Coins class="size-6" /> AI Calling credits</h1>

        <form class="mb-4 flex gap-2" @submit.prevent="find">
            <input v-model="search" placeholder="Search by workspace name or email" aria-label="Search by workspace name or email" class="h-9 flex-1 rounded-md border bg-background px-3 text-sm" />
            <button class="h-9 rounded-md border px-4 text-sm">Search</button>
        </form>

        <div class="mb-6 grid gap-6 md:grid-cols-2">
            <ul class="divide-y rounded-lg border bg-card">
                <li v-if="!orgs.length" class="p-4 text-sm text-muted-foreground">No workspaces found.</li>
                <li
                    v-for="o in orgs"
                    :key="o.id"
                    class="flex cursor-pointer items-center justify-between gap-3 p-3 text-sm hover:bg-muted/50"
                    :class="form.organization_id === o.id ? 'bg-muted' : ''"
                    @click="form.organization_id = o.id"
                >
                    <div class="min-w-0">
                        <div class="truncate">{{ o.name }}</div>
                        <div v-if="o.emails.length" class="flex gap-1 text-xs text-muted-foreground" :title="o.emails.join(', ')">
                            <span class="truncate">{{ o.emails[0] }}</span>
                            <span v-if="o.emails.length > 1" class="shrink-0">+{{ o.emails.length - 1 }} more</span>
                        </div>
                    </div>
                    <span class="shrink-0 text-muted-foreground">{{ o.balance.toLocaleString() }} credits</span>
                </li>
            </ul>

            <form class="space-y-3 rounded-lg border bg-card p-4" @submit.prevent="grant">
                <div class="text-sm font-medium">
                    {{ form.organization_id ? orgs.find((o) => o.id === form.organization_id)?.name ?? 'Selected workspace' : 'Pick a workspace on the left' }}
                </div>
                <label class="block text-sm">
                    Credits (negative to remove)
                    <input v-model="form.credits" type="number" step="1" class="mt-1 h-9 w-full rounded-md border bg-background px-3" />
                </label>
                <label class="block text-sm">
                    Note (optional)
                    <input v-model="form.note" maxlength="120" class="mt-1 h-9 w-full rounded-md border bg-background px-3" />
                </label>
                <div v-if="form.errors.credits || form.errors.organization_id" class="text-xs text-destructive">
                    {{ form.errors.credits || form.errors.organization_id }}
                </div>
                <button :disabled="form.processing || !form.organization_id || !form.credits" class="h-9 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground disabled:opacity-50">
                    Apply
                </button>
            </form>
        </div>

        <h2 class="mb-2 text-sm font-medium">Recent credit changes</h2>
        <ul class="divide-y rounded-lg border bg-card">
            <li v-if="!recent.length" class="p-4 text-sm text-muted-foreground">Nothing yet.</li>
            <li v-for="r in recent" :key="r.id" class="flex items-center justify-between gap-3 p-3 text-sm">
                <div class="min-w-0">
                    <div>{{ r.organization }} <span class="text-muted-foreground">· {{ r.description }}</span></div>
                    <div class="text-xs text-muted-foreground">{{ when(r.at) }}</div>
                </div>
                <div class="font-medium">{{ r.credits > 0 ? '+' : '' }}{{ r.credits }}</div>
            </li>
        </ul>
    </div>
</template>
