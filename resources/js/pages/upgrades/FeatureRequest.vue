<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { Loader2, MessageSquarePlus, Send } from '@lucide/vue';
import { computed } from 'vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'New Feature Request Privilege' }] },
});

const page = usePage();
const sent = computed(() => (page.props.flash as { success?: string })?.success);

const types = ['New feature', 'Integration', 'Automation', 'AI enhancement', 'Workflow improvement'];
const form = useForm({ type: types[0], title: '', details: '' });

function submit() {
    form.post('/upgrades/feature-requests', { preserveScroll: true, onSuccess: () => form.reset() });
}

const requestable = [
    { title: 'New Features', text: "Suggest additional tools and capabilities you'd love to see inside SociFusion." },
    { title: 'Third-Party Integrations', text: 'Request integrations with other software, platforms, and business applications.' },
    { title: 'New Automations', text: "Tell us about repetitive tasks you'd love SociFusion to handle automatically." },
    { title: 'AI Enhancements', text: 'Suggest smarter ways to discover prospects, engage leads, manage conversations, and convert opportunities.' },
    { title: 'Workflow Improvements', text: 'Share ideas that could make SociFusion easier, faster, and more powerful to use.' },
];

const steps = [
    'Tell us about your idea and the problem it solves.',
    'Submit your request directly to our development team using the form below.',
    'Our team will review your suggestion, evaluate its feasibility, and consider it for future development.',
    'If approved, your requested feature may be added to SociFusion in a future update.',
];

const card = 'rounded-2xl border border-border bg-card p-5 shadow-sm sm:p-6';
const field = 'w-full rounded-xl border border-border bg-background px-3 py-2.5 text-sm';
</script>

<template>
    <Head title="New Feature Request Privilege" />

    <BonusPageShell
        title="Have An Idea That Could Make SociFusion Even More Powerful? We Want To Hear It!"
        subtitle="One of the things we believe in at SociFusion is continuous innovation."
        badge="New Feature Request Privilege"
        :icon="MessageSquarePlus"
    >
        <div class="space-y-3 text-sm leading-relaxed text-muted-foreground">
            <p>And who better to help us decide what to build next than the people actually using the platform?</p>
            <p>As a SociFusion customer, you're getting an exclusive opportunity to submit your ideas, feature requests, integrations, and automation suggestions directly to our development team.</p>
            <p>Whether it's a new AI capability, an additional communication channel, a smarter automation, an integration with your favourite business tool, or an entirely new feature that could make your customer acquisition process easier, we want to hear about it!</p>
        </div>

        <template #extra>
            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">What Can You Request?</h2>
                <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                    <li v-for="item in requestable" :key="item.title" class="rounded-xl border border-border p-4">
                        <h3 class="text-sm font-semibold text-foreground">{{ item.title }}</h3>
                        <p class="mt-1 text-xs leading-relaxed text-muted-foreground">{{ item.text }}</p>
                    </li>
                </ul>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Here's How It Works</h2>
                <ol class="mt-4 space-y-3">
                    <li v-for="(step, index) in steps" :key="step" class="flex gap-3">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">{{ index + 1 }}</span>
                        <p class="pt-1 text-sm text-muted-foreground">{{ step }}</p>
                    </li>
                </ol>
                <div class="mt-5 space-y-3 border-t border-border pt-4 text-sm leading-relaxed text-muted-foreground">
                    <p class="font-semibold text-foreground">Your ideas could shape the future of SociFusion!</p>
                    <p>We can't promise every suggestion will be implemented, but every genuine request will be considered.</p>
                    <p>We're building SociFusion to become an increasingly powerful customer acquisition platform, and your feedback can help us make it even better.</p>
                    <p class="font-medium text-foreground">You dream it. You request it. We review it. We build it!</p>
                </div>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Submit Your Feature Request Below</h2>
                <p class="mt-1 text-sm text-muted-foreground">Help us make SociFusion better for you and thousands of other entrepreneurs and businesses.</p>

                <p v-if="sent" class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-2.5 text-sm text-green-800 dark:border-green-900/40 dark:bg-green-950/30 dark:text-green-300">
                    {{ sent }}
                </p>

                <form class="mt-4 grid gap-4" @submit.prevent="submit">
                    <fieldset class="grid gap-2">
                        <legend class="mb-2 text-sm font-medium">What kind of request is it?</legend>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="type in types"
                                :key="type"
                                type="button"
                                class="cursor-pointer rounded-full border px-3 py-1.5 text-xs font-medium transition-colors"
                                :class="form.type === type ? 'border-primary bg-primary text-primary-foreground' : 'border-border text-muted-foreground hover:bg-muted'"
                                :aria-pressed="form.type === type"
                                @click="form.type = type"
                            >
                                {{ type }}
                            </button>
                        </div>
                    </fieldset>
                    <label class="grid gap-1.5 text-sm">
                        <span class="font-medium">Your idea in one line</span>
                        <input v-model="form.title" required maxlength="150" :class="field" />
                        <span v-if="form.errors.title" class="text-xs text-red-600">{{ form.errors.title }}</span>
                    </label>
                    <label class="grid gap-1.5 text-sm">
                        <span class="font-medium">What problem does it solve?</span>
                        <textarea v-model="form.details" required maxlength="5000" rows="5" :class="field" />
                        <span v-if="form.errors.details" class="text-xs text-red-600">{{ form.errors.details }}</span>
                    </label>
                    <button
                        type="submit"
                        class="inline-flex w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-primary-foreground transition-colors hover:bg-primary/90 disabled:opacity-60 sm:w-fit"
                        :disabled="form.processing"
                    >
                        <Loader2 v-if="form.processing" class="size-4 animate-spin" />
                        <Send v-else class="size-4" />
                        Send my request
                    </button>
                </form>
            </section>
        </template>
    </BonusPageShell>
</template>
