<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy, Globe, Loader2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'White label', href: '/reseller/white-label' },
        ],
    },
});

const props = defineProps<{
    platformName: string;
    settings: {
        brand_name: string;
        primary_color: string;
        appearance: string;
        support_email: string;
        hide_powered_by: boolean;
        login_heading: string;
        login_text: string;
        logo_url: string | null;
        favicon_url: string | null;
    };
    domainsAvailable: boolean;
    domain: {
        name: string;
        status: 'waiting' | 'securing' | 'live';
        message: string | null;
        url: string | null;
        records: { type: string; name: string; value: string }[];
    } | null;
}>();

const page = usePage();
const success = computed(() => (page.props.flash as { success?: string })?.success);

const form = useForm({
    brand_name: props.settings.brand_name,
    primary_color: props.settings.primary_color,
    appearance: props.settings.appearance,
    support_email: props.settings.support_email,
    hide_powered_by: props.settings.hide_powered_by,
    login_heading: props.settings.login_heading,
    login_text: props.settings.login_text,
    logo: null as File | null,
    favicon: null as File | null,
    remove_logo: false,
    remove_favicon: false,
});

const swatch = computed(() => (/^#[0-9a-f]{6}$/i.test(form.primary_color) ? form.primary_color : '#2563eb'));

function pick(kind: 'logo' | 'favicon', event: Event) {
    form[kind] = (event.target as HTMLInputElement).files?.[0] ?? null;
    form[kind === 'logo' ? 'remove_logo' : 'remove_favicon'] = false;
}

function save() {
    form.post('/reseller/white-label', {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.logo = null;
            form.favicon = null;
            form.remove_logo = false;
            form.remove_favicon = false;
        },
    });
}

const domainForm = useForm({ domain: '' });
const checking = ref(false);

function addDomain() {
    domainForm.post('/reseller/white-label/domain', { preserveScroll: true, onSuccess: () => domainForm.reset() });
}

function checkDomain() {
    router.post('/reseller/white-label/domain/check', {}, {
        preserveScroll: true,
        onStart: () => (checking.value = true),
        onFinish: () => (checking.value = false),
    });
}

function removeDomain() {
    if (!confirm(`Disconnect ${props.domain?.name}? Your team will no longer be able to open the app there.`)) return;
    router.delete('/reseller/white-label/domain', { preserveScroll: true });
}

const copied = ref('');

async function copy(value: string) {
    await navigator.clipboard.writeText(value);
    copied.value = value;
    setTimeout(() => (copied.value = ''), 1500);
}

const statusLabel = { waiting: 'Waiting for your records', securing: 'Setting up security', live: 'Live' };
const statusClass = {
    waiting: 'bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300',
    securing: 'bg-blue-100 text-blue-800 dark:bg-blue-950/50 dark:text-blue-300',
    live: 'bg-green-100 text-green-800 dark:bg-green-950/50 dark:text-green-300',
};
const fileClass =
    'block w-full text-sm text-muted-foreground file:mr-3 file:rounded-lg file:border file:border-border file:bg-muted file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-foreground';
</script>

<template>
    <Head title="White label" />

    <div class="flex max-w-3xl flex-col gap-5 p-4 md:p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">White label</h1>
            <p class="mt-1 text-sm text-muted-foreground">
                Give your clients the app under your own name, colours and web address. Your brand shows on your own
                domain and in emails to your users.
            </p>
        </div>

        <p v-if="success" class="rounded-xl border border-green-200 bg-green-50 px-4 py-2.5 text-sm text-green-800 dark:border-green-900/40 dark:bg-green-950/30 dark:text-green-300">
            {{ success }}
        </p>

        <form class="grid gap-5 rounded-xl border border-border bg-card p-5 shadow-sm" @submit.prevent="save">
            <h2 class="text-base font-semibold">Your brand</h2>

            <div class="grid gap-2">
                <Label for="brand_name">Brand name</Label>
                <Input id="brand_name" v-model="form.brand_name" required maxlength="60" placeholder="Acme Outreach" />
                <InputError :message="form.errors.brand_name" />
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label for="logo">Logo</Label>
                    <img v-if="settings.logo_url && !form.remove_logo" :src="settings.logo_url" alt="Current logo" class="size-14 rounded-lg border border-border bg-muted object-contain p-1" />
                    <input id="logo" type="file" accept="image/png,image/jpeg,image/webp" :class="fileClass" @change="pick('logo', $event)" />
                    <p class="text-xs text-muted-foreground">Square PNG, JPG or WebP, up to 1 MB.</p>
                    <button v-if="settings.logo_url && !form.remove_logo" type="button" class="w-fit text-xs text-muted-foreground underline" @click="form.remove_logo = true">Remove logo</button>
                    <InputError :message="form.errors.logo" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="favicon">Browser tab icon</Label>
                    <img v-if="settings.favicon_url && !form.remove_favicon" :src="settings.favicon_url" alt="Current tab icon" class="size-14 rounded-lg border border-border bg-muted object-contain p-2" />
                    <input id="favicon" type="file" accept="image/png,.ico" :class="fileClass" @change="pick('favicon', $event)" />
                    <p class="text-xs text-muted-foreground">PNG or ICO, up to 256 KB. Your logo is used if empty.</p>
                    <button v-if="settings.favicon_url && !form.remove_favicon" type="button" class="w-fit text-xs text-muted-foreground underline" @click="form.remove_favicon = true">Remove icon</button>
                    <InputError :message="form.errors.favicon" />
                </div>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label for="primary_color">Theme colour</Label>
                    <div class="flex items-center gap-2">
                        <input type="color" :value="swatch" aria-label="Pick theme colour" class="h-9 w-11 shrink-0 cursor-pointer rounded-md border border-border bg-background p-1" @input="form.primary_color = ($event.target as HTMLInputElement).value" />
                        <Input id="primary_color" v-model="form.primary_color" placeholder="#2563eb" maxlength="7" />
                    </div>
                    <p class="text-xs text-muted-foreground">Used for buttons, links and highlights. Leave empty for the default.</p>
                    <InputError :message="form.errors.primary_color" />
                </div>
                <div class="grid content-start gap-2">
                    <Label>Default look</Label>
                    <AppSelect v-model="form.appearance" class="w-full">
                        <option value="system">Match the visitor's device</option>
                        <option value="light">Light</option>
                        <option value="dark">Dark</option>
                    </AppSelect>
                    <p class="text-xs text-muted-foreground">People can still switch for themselves.</p>
                    <InputError :message="form.errors.appearance" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="support_email">Support email</Label>
                <Input id="support_email" v-model="form.support_email" type="email" placeholder="help@yourbrand.com" />
                <p class="text-xs text-muted-foreground">Shown to your users, and replies to emails go here.</p>
                <InputError :message="form.errors.support_email" />
            </div>

            <div class="grid gap-2">
                <Label for="login_heading">Sign-in page heading</Label>
                <Input id="login_heading" v-model="form.login_heading" maxlength="80" placeholder="Log in to your account" />
                <InputError :message="form.errors.login_heading" />
            </div>
            <div class="grid gap-2">
                <Label for="login_text">Sign-in page text</Label>
                <Input id="login_text" v-model="form.login_text" maxlength="200" placeholder="Enter your email and password below to log in" />
                <InputError :message="form.errors.login_text" />
            </div>

            <Label for="hide_powered_by" class="flex items-center gap-3">
                <Checkbox id="hide_powered_by" v-model="form.hide_powered_by" />
                <span>Hide “Powered by {{ platformName }}”</span>
            </Label>

            <div>
                <Button type="submit" :disabled="form.processing">
                    <Loader2 v-if="form.processing" class="size-4 animate-spin" />
                    Save brand
                </Button>
            </div>
        </form>

        <section class="grid gap-4 rounded-xl border border-border bg-card p-5 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-base font-semibold"><Globe class="size-4" /> Your domain</h2>
                <span v-if="domain && domainsAvailable" class="rounded-full px-2.5 py-1 text-xs font-medium" :class="statusClass[domain.status]">
                    {{ statusLabel[domain.status] }}
                </span>
            </div>

            <p v-if="!domainsAvailable" class="text-sm text-muted-foreground">
                Custom domains are not available yet. You can set up your brand now and connect a domain later.
            </p>

            <template v-else-if="!domain">
                <p class="text-sm text-muted-foreground">
                    Use a subdomain of a domain you own, such as <span class="font-medium text-foreground">app.yourbrand.com</span>.
                </p>
                <form class="flex flex-col gap-2 sm:flex-row" @submit.prevent="addDomain">
                    <Input v-model="domainForm.domain" required placeholder="app.yourbrand.com" aria-label="Your domain" />
                    <Button type="submit" :disabled="domainForm.processing">Add domain</Button>
                </form>
                <InputError :message="domainForm.errors.domain" />
            </template>

            <template v-else>
                <p class="text-sm font-medium">{{ domain.name }}</p>
                <p v-if="domain.status === 'live'" class="text-sm text-muted-foreground">
                    Your users can sign in at
                    <a :href="`${domain.url}/login`" target="_blank" rel="noopener" class="text-primary underline">{{ domain.url }}</a>.
                    Keep the records below in place.
                </p>
                <p v-else class="text-sm text-muted-foreground">
                    Where you manage your domain, create these records, then press “Check connection”. Some providers
                    only want the part of the name before your domain.
                </p>

                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                <th class="px-3 py-2 text-left text-muted-foreground">Type</th>
                                <th class="px-3 py-2 text-left text-muted-foreground">Name</th>
                                <th class="px-3 py-2 text-left text-muted-foreground">Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="record in domain.records" :key="record.type + record.name">
                                <td class="px-3 py-2 font-medium">{{ record.type }}</td>
                                <td v-for="value in [record.name, record.value]" :key="value" class="px-3 py-2">
                                    <button type="button" class="flex items-start gap-1.5 text-left font-mono text-xs break-all hover:text-primary" :title="`Copy ${value}`" @click="copy(value)">
                                        <span>{{ value }}</span>
                                        <Check v-if="copied === value" class="size-3.5 shrink-0 text-green-600" />
                                        <Copy v-else class="size-3.5 shrink-0 text-muted-foreground" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-if="domain.message" class="rounded-lg border border-border bg-muted/50 px-3 py-2 text-sm">{{ domain.message }}</p>

                <div class="flex flex-wrap gap-2">
                    <Button v-if="domain.status !== 'live'" type="button" :disabled="checking" @click="checkDomain">
                        <Loader2 v-if="checking" class="size-4 animate-spin" />
                        Check connection
                    </Button>
                    <Button type="button" variant="outline" @click="removeDomain">Disconnect domain</Button>
                </div>
            </template>
        </section>
    </div>
</template>
