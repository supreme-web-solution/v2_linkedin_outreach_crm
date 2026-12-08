<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Briefcase, CheckCircle2, MessageCircle } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'DFY Agency Accelerator' }] },
});

const phone = '+1 (213) 302-4358';
const whatsapp = `https://wa.me/12133024358?text=${encodeURIComponent("Hi, I'm ready to activate my DFY Agency Accelerator.")}`;

const steps = [
    {
        title: 'Agency Setup & Branding',
        text: "We'll work with you to establish your agency identity, set up your agency website, position your services, and prepare the essential assets needed to present your business professionally.",
    },
    {
        title: 'Client Acquisition Campaign Setup',
        text: 'Our team will configure your prospecting and outreach operations, identify suitable businesses, and begin reaching out to potential clients using SociFusion and the agreed campaign strategy.',
    },
    {
        title: '30-Day DFY Agency Operation',
        text: "For the first 30 days, our team will work alongside you to operate your agency's client acquisition activities, follow up with prospects, and identify businesses expressing interest in your services.",
    },
    {
        title: 'Prospect Handover & Client Conversion',
        text: "When interested prospects are ready to take the next step, we'll notify you, help coordinate the invoicing process, and help you coordinate the fulfilment of the service. Your clients pay you directly into your own account.",
    },
];

const included = [
    { title: 'Professionally Set Up Agency Website', text: 'Your own branded agency website with professionally presented services and sales-focused content.' },
    { title: 'Dedicated Client Acquisition Team', text: 'Our virtual assistants work on prospect research, outreach, and follow-up activities.' },
    { title: 'Prospect Discovery & Outreach', text: 'Targeted business prospecting and outreach campaigns designed to generate genuine sales opportunities.' },
    { title: 'Weekly Performance Reports', text: 'Updates showing prospects contacted, outreach activity, and interested prospects generated.' },
    { title: 'Private VIP WhatsApp Access', text: 'A direct communication channel to coordinate onboarding, implementation, and progress with our team.' },
    { title: 'Prospect Handover & Invoicing Assistance', text: "We'll notify you when prospects express interest and help coordinate the next steps towards closing them as clients." },
];

const details = [
    { title: 'Your Full Name', text: 'The name associated with your purchase.' },
    { title: 'Your Purchase Email', text: 'The email address used during checkout.' },
    { title: 'Your Agency Name', text: 'Your preferred agency name, if you already have one.' },
    { title: 'Your Target Market', text: 'Which country or geographical market would you like to target?' },
    { title: 'Your Preferred Niche', text: 'What types of businesses would you like your agency to serve?' },
];

const button =
    'inline-flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-emerald-700 sm:w-auto';
const card = 'rounded-2xl border border-border bg-card p-5 shadow-sm sm:p-6';
</script>

<template>
    <Head title="DFY Agency Accelerator" />

    <BonusPageShell
        title="Congratulations! Your DFY Agency Accelerator Journey Starts NOW!"
        subtitle="You've just taken a major step towards building your own client acquisition agency, and we're excited to help you bring it to life."
        badge="Purchase confirmed"
        :icon="Briefcase"
    >
        <div class="space-y-4">
            <p class="text-sm leading-relaxed text-muted-foreground">
                Your purchase is confirmed. Your next step is to connect with our private onboarding team on WhatsApp so we
                can get your agency activation started.
            </p>
            <h2 class="text-base font-semibold text-foreground">Your First Step: Activate Your Agency</h2>
            <p class="text-sm leading-relaxed text-muted-foreground">
                Our team is ready to personally guide you through the onboarding process and gather the information needed to
                get your agency up and running.
            </p>
            <a :href="whatsapp" target="_blank" rel="noopener noreferrer" :class="button">
                <MessageCircle class="size-4" /> Activate My Agency on WhatsApp
            </a>
            <p class="text-xs text-muted-foreground">Private onboarding contact: {{ phone }}</p>
        </div>

        <template #extra>
            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Here's What Happens Next</h2>
                <p class="mt-1 text-sm text-muted-foreground">Your agency implementation journey is organized into four simple stages.</p>
                <ol class="mt-5 space-y-5">
                    <li v-for="(step, index) in steps" :key="step.title" class="flex gap-3">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">{{ index + 1 }}</span>
                        <div>
                            <h3 class="text-sm font-semibold text-foreground">Step {{ index + 1 }}: {{ step.title }}</h3>
                            <p class="mt-1 text-sm leading-relaxed text-muted-foreground">{{ step.text }}</p>
                        </div>
                    </li>
                </ol>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Here's What Your Accelerator Includes</h2>
                <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                    <li v-for="item in included" :key="item.title" class="rounded-xl border border-border p-4">
                        <CheckCircle2 class="size-4 text-emerald-600" />
                        <h3 class="mt-2 text-sm font-semibold text-foreground">{{ item.title }}</h3>
                        <p class="mt-1 text-xs leading-relaxed text-muted-foreground">{{ item.text }}</p>
                    </li>
                </ul>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Before We Get Started, We Need A Few Details From You</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    To make your onboarding as smooth as possible, please have the following information ready when you contact us:
                </p>
                <ol class="mt-4 list-decimal space-y-2 pl-5 text-sm text-muted-foreground">
                    <li v-for="detail in details" :key="detail.title">
                        <span class="font-medium text-foreground">{{ detail.title }}:</span> {{ detail.text }}
                    </li>
                </ol>
                <p class="mt-4 text-sm text-muted-foreground">
                    Don't worry if you haven't figured everything out yet. Our team will help you work through the details.
                </p>
            </section>

            <section :class="card">
                <p class="text-xs font-semibold uppercase tracking-wide text-primary">Next step: your private onboarding starts here</p>
                <h2 class="mt-1 text-lg font-semibold text-foreground">Let's Get Your Agency Off The Ground!</h2>
                <div class="mt-2 space-y-3 text-sm leading-relaxed text-muted-foreground">
                    <p>We don't want you getting lost in support tickets or waiting around wondering what happens next.</p>
                    <p>That's why we've made your onboarding personal.</p>
                    <p>Reach out to us directly on WhatsApp, introduce yourself, and let us know you're ready to activate your DFY Agency Accelerator.</p>
                </div>
                <a :href="whatsapp" target="_blank" rel="noopener noreferrer" :class="[button, 'mt-5']">
                    <MessageCircle class="size-4" /> Click here to start my onboarding
                </a>
                <p class="mt-2 text-xs text-muted-foreground">Direct WhatsApp access: {{ phone }}</p>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">A Final Word From Victory</h2>
                <div class="mt-2 space-y-3 text-sm leading-relaxed text-muted-foreground">
                    <p>I want you to understand something: the objective here isn't simply to give you another website or another software tool.</p>
                    <p>We want to help you put a real business operation in place, get your agency in front of potential clients, and create opportunities to generate revenue by offering services businesses already need.</p>
                    <p>You've made the investment. Now let's work together to put it into action!</p>
                    <p>Looking forward to welcoming you personally.</p>
                </div>
                <p class="mt-4 text-sm font-semibold text-foreground">Victory Akpos</p>
                <p class="text-xs text-muted-foreground">Founder, SociFusion</p>
            </section>
        </template>
    </BonusPageShell>
</template>
