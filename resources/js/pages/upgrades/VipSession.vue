<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { CheckCircle2, MessageCircle, Rocket } from '@lucide/vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'VIP Campaign Activation Session' }] },
});

const whatsapp = `https://wa.me/12133024358?text=${encodeURIComponent("Hi, I'd like to request my Founder-Led Campaign Activation Session.")}`;

const goals = [
    { title: 'Choose Your Campaign Objective', text: 'Identify what you want to promote and the type of prospects you want to reach.' },
    { title: 'Define Your Target Audience', text: 'Establish the ideal prospects and businesses your campaign should target.' },
    { title: 'Configure Your Campaign', text: 'Walk through the relevant SociFusion features and campaign settings.' },
    { title: 'Set Up Your Outreach', text: 'Configure your prospect engagement, messaging, and follow-up strategy.' },
    { title: 'Activate Your Campaign', text: 'Work together to launch your actual campaign so you can begin putting SociFusion to work.' },
];

const steps = [
    "Decide which product, service, or offer you'd like to promote.",
    'Click the WhatsApp button below and send us a message requesting your Founder-Led Campaign Activation Session.',
    'Our team will get in touch to arrange a mutually convenient Zoom meeting.',
    "Join your private session with Victory and his team, and let's get your campaign up and running!",
];

const privileges = [
    'Private, live Zoom implementation session.',
    'Direct guidance from Victory Akpos and his team.',
    'Campaign setup based on an offer of your choice.',
    'Hands-on SociFusion configuration and activation.',
    'Valid for 12 months from your purchase date.',
];

const card = 'rounded-2xl border border-border bg-card p-5 shadow-sm sm:p-6';
</script>

<template>
    <Head title="VIP Campaign Activation Session" />

    <BonusPageShell
        title="Don't Just Learn SociFusion. Let's Put It To Work Together!"
        subtitle="Imagine having Victory Akpos and his team personally walk you through setting up and activating an actual customer acquisition campaign for an offer of your choice!"
        badge="VIP Campaign Activation Session"
        :icon="Rocket"
    >
        <div class="space-y-3 text-sm leading-relaxed text-muted-foreground">
            <p>That's exactly what this exclusive privilege gives you.</p>
            <p>As an eligible SociFusion customer, you get a private, live Zoom implementation session with Victory and his team, where we'll work alongside you to configure your campaign, put the essential pieces in place, and get it activated.</p>
            <p>This isn't another pre-recorded tutorial or generic software walkthrough. It's a hands-on implementation session focused on YOUR business, YOUR offer, and YOUR campaign.</p>
        </div>

        <template #extra>
            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Here's What We'll Help You Accomplish</h2>
                <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                    <li v-for="goal in goals" :key="goal.title" class="rounded-xl border border-border p-4">
                        <h3 class="text-sm font-semibold text-foreground">{{ goal.title }}</h3>
                        <p class="mt-1 text-xs leading-relaxed text-muted-foreground">{{ goal.text }}</p>
                    </li>
                </ul>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">How To Claim Your Private Session</h2>
                <ol class="mt-4 space-y-3">
                    <li v-for="(step, index) in steps" :key="step" class="flex gap-3">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">{{ index + 1 }}</span>
                        <p class="pt-1 text-sm text-muted-foreground">{{ step }}</p>
                    </li>
                </ol>
            </section>

            <section :class="card">
                <h2 class="text-base font-semibold text-foreground">Your Exclusive Privilege</h2>
                <ul class="mt-4 space-y-2.5">
                    <li v-for="item in privileges" :key="item" class="flex items-start gap-2.5 text-sm text-muted-foreground">
                        <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-emerald-600" />
                        {{ item }}
                    </li>
                </ul>
            </section>

            <section :class="card">
                <h2 class="text-lg font-semibold text-foreground">Ready To Get Your Campaign Off The Ground?</h2>
                <div class="mt-2 space-y-3 text-sm leading-relaxed text-muted-foreground">
                    <p>Don't spend weeks trying to figure everything out on your own.</p>
                    <p>Bring your offer, bring your questions, and let's work together to get your campaign activated!</p>
                    <p class="font-semibold text-foreground">Your business. Your offer. Your campaign. Let's make it happen!</p>
                    <p>Connect with us directly on WhatsApp to request your Founder-Led Activation Session:</p>
                </div>
                <a
                    :href="whatsapp"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-emerald-700 sm:w-auto"
                >
                    <MessageCircle class="size-4" /> Claim your exclusive session
                </a>
                <p class="mt-2 text-xs text-muted-foreground">WhatsApp: +1 (213) 302-4358</p>
                <p class="mt-5 text-sm text-muted-foreground">We look forward to working with you!</p>
                <p class="mt-3 text-sm font-semibold text-foreground">Victory Akpos</p>
                <p class="text-xs text-muted-foreground">Founder, SociFusion</p>
            </section>
        </template>
    </BonusPageShell>
</template>
