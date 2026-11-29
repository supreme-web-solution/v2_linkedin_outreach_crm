<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Phone, ShieldCheck } from '@lucide/vue';

const props = defineProps<{ disabled?: boolean }>();

const countries = [
    { code: 'US', name: 'United States' },
    { code: 'GB', name: 'United Kingdom' },
    { code: 'CA', name: 'Canada' },
    { code: 'AU', name: 'Australia' },
    { code: 'IE', name: 'Ireland' },
    { code: 'DE', name: 'Germany' },
    { code: 'FR', name: 'France' },
    { code: 'ES', name: 'Spain' },
    { code: 'NZ', name: 'New Zealand' },
];

const loading = ref(true);
const free = ref<{ e164: string; country: string }[]>([]);
const canBuy = ref(true);
const message = ref('');
const busy = ref<string | null>(null);

const showNew = ref(false);
const country = ref('US');
const areaCode = ref('');
const searching = ref(false);
const results = ref<{ e164: string; locality: string | null }[]>([]);
const searched = ref(false);

// Countries where a number is only sold after an identity check.
const idCheck = ref<string[]>([]);
const supportEmail = ref<string | null>(null);
const needsCheck = computed(() => idCheck.value.includes(country.value));
const countryName = computed(
    () => countries.find((c) => c.code === country.value)?.name,
);
// Results belong to the country they were searched in.
watch(country, () => {
    results.value = [];
    searched.value = false;
    message.value = '';
});

// Numbers asked for that are still being approved, or were turned down.
const pending = ref<
    {
        e164: string;
        country: string;
        state: 'waiting' | 'action' | 'setup' | 'declined';
        reason: string | null;
        verify_url: string | null;
    }[]
>([]);
const states = {
    waiting: 'Waiting for approval, usually 1 to 3 business days',
    action: 'Needs attention. Contact support.',
    setup: 'Being set up',
    declined: 'Not approved',
};
const nameOf = (code: string) =>
    countries.find((c) => c.code === code)?.name ?? code;
// The identity check page sends people back with this in the address.
const justSent =
    new URLSearchParams(window.location.search).get('kyc') === 'submitted';
const verifying = ref(false);

function verify() {
    router.post(
        '/ai-calling/numbers/id-check',
        { country: country.value },
        {
            preserveScroll: true,
            onStart: () => (verifying.value = true),
            onFinish: () => (verifying.value = false),
        },
    );
}

// A number waiting for "get this one too?".
const another = ref('');
const askAnother = ref(false);

async function getJson(url: string) {
    const res = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });

    return res.json();
}

async function load() {
    loading.value = true;

    try {
        const data = await getJson('/ai-calling/numbers/free');
        free.value = data.numbers ?? [];
        canBuy.value = data.can_buy ?? false;
        idCheck.value = data.id_check ?? [];
        supportEmail.value = data.support_email ?? null;
        pending.value = data.pending ?? [];
        message.value = data.message ?? '';
        showNew.value = free.value.length === 0 && canBuy.value;
    } catch {
        message.value =
            'We could not load numbers right now. Please try again.';
    } finally {
        loading.value = false;
    }
}

async function search() {
    searching.value = true;
    message.value = '';

    try {
        const q = new URLSearchParams({
            country: country.value,
            ...(areaCode.value ? { area_code: areaCode.value } : {}),
        });
        const data = await getJson(`/ai-calling/numbers/search?${q}`);
        results.value = data.numbers ?? [];
        message.value = data.message ?? '';
        searched.value = true;
    } catch {
        message.value =
            'We could not search for numbers right now. Please try again.';
    } finally {
        searching.value = false;
    }
}

function pick(e164: string, isNew: boolean, confirmed = false) {
    busy.value = e164;
    router.post(
        isNew ? '/ai-calling/numbers/buy' : '/ai-calling/numbers',
        isNew ? { e164, country: country.value, another: confirmed } : { e164 },
        {
            preserveScroll: true,
            onSuccess: () => load(),
            onError: (errors) => {
                if (errors.another_number) {
                    another.value = e164;
                    askAnother.value = true;
                } else {
                    load();
                }
            },
            onFinish: () => (busy.value = null),
        },
    );
}

function confirmAnother() {
    askAnother.value = false;
    pick(another.value, true, true);
}

const pretty = (e164: string) => e164;

onMounted(() => {
    if (!props.disabled) {
        load();
    } else {
        loading.value = false;
    }
});
</script>

<template>
    <div class="space-y-3">
        <div v-if="loading" class="text-sm text-muted-foreground">
            Looking for numbers…
        </div>

        <template v-else>
            <p
                v-if="justSent"
                role="status"
                class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm"
            >
                Your details were sent. The number appears here once it is
                approved, usually within 1 to 3 business days.
            </p>

            <div v-if="pending.length">
                <div class="mb-2 text-sm font-medium">Requested numbers</div>
                <ul class="space-y-2">
                    <li
                        v-for="(p, i) in pending"
                        :key="p.e164 || i"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm"
                    >
                        <span class="min-w-0">
                            <span class="block font-medium">{{
                                p.e164 || `Number in ${nameOf(p.country)}`
                            }}</span>
                            <span
                                class="block text-xs"
                                :class="
                                    p.state === 'waiting' || p.state === 'setup'
                                        ? 'text-muted-foreground'
                                        : 'text-amber-600 dark:text-amber-400'
                                "
                                >{{ states[p.state]
                                }}<template v-if="p.reason"
                                    >: {{ p.reason }}</template
                                ></span
                            >
                        </span>
                        <Button v-if="p.verify_url" as-child size="sm">
                            <a
                                :href="p.verify_url"
                                target="_blank"
                                rel="noopener"
                                >Finish photo ID check</a
                            >
                        </Button>
                        <a
                            v-else-if="
                                (p.state === 'action' ||
                                    p.state === 'declined') &&
                                supportEmail
                            "
                            :href="`mailto:${supportEmail}`"
                            class="text-xs font-medium text-primary underline"
                            >Contact support</a
                        >
                    </li>
                </ul>
            </div>
            <div v-if="free.length">
                <div class="mb-2 text-sm font-medium">Pick a number</div>
                <ul class="space-y-2">
                    <li
                        v-for="n in free"
                        :key="n.e164"
                        class="flex items-center justify-between rounded-md border px-3 py-2 text-sm"
                    >
                        <span class="flex items-center gap-2"
                            ><Phone class="size-4 text-muted-foreground" />
                            {{ pretty(n.e164) }}</span
                        >
                        <Button
                            size="sm"
                            :disabled="busy !== null"
                            @click="pick(n.e164, false)"
                        >
                            {{
                                busy === n.e164
                                    ? 'Setting up…'
                                    : 'Use this number'
                            }}
                        </Button>
                    </li>
                </ul>
            </div>

            <div v-if="canBuy">
                <button
                    v-if="free.length && !showNew"
                    type="button"
                    class="text-sm font-medium text-primary underline-offset-2 hover:underline"
                    @click="showNew = true"
                >
                    Get a different number
                </button>

                <div v-if="showNew" class="space-y-3">
                    <div class="text-sm font-medium">
                        {{
                            free.length
                                ? 'Get a different number'
                                : 'Get a phone number'
                        }}
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Choose where your calls should come from. Leads are more
                        likely to pick up a local number.
                    </p>
                    <form class="flex flex-wrap gap-2" @submit.prevent="search">
                        <AppSelect
                            v-model="country"
                            class="h-9 rounded-md border bg-background px-3 text-sm"
                        >
                            <option
                                v-for="c in countries"
                                :key="c.code"
                                :value="c.code"
                            >
                                {{ c.name
                                }}{{
                                    idCheck.includes(c.code)
                                        ? ' (ID check)'
                                        : ''
                                }}
                            </option>
                        </AppSelect>
                        <template v-if="!needsCheck">
                            <input
                                v-model="areaCode"
                                placeholder="Area code (optional)"
                                class="h-9 w-44 rounded-md border bg-background px-3 text-sm"
                            />
                            <Button type="submit" :disabled="searching">{{
                                searching ? 'Searching…' : 'Find numbers'
                            }}</Button>
                        </template>
                    </form>

                    <div
                        v-if="needsCheck"
                        class="space-y-3 rounded-xl border bg-muted/40 p-4 text-sm"
                    >
                        <p>
                            A number in {{ countryName }} needs a one-off
                            identity check. Have your ID or business
                            registration and proof of address ready.
                        </p>
                        <Button
                            type="button"
                            :disabled="verifying"
                            @click="verify"
                        >
                            <ShieldCheck class="size-4" />
                            {{ verifying ? 'Opening…' : 'Verify identity' }}
                        </Button>
                        <p class="text-xs text-muted-foreground">
                            The form may call it a WhatsApp Business number. It
                            is the number your calls will use.
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Approval usually takes 1 to 3 business days. The
                            monthly charge starts once the number is ready.
                        </p>
                    </div>

                    <ul v-if="results.length" class="space-y-2">
                        <li
                            v-for="n in results"
                            :key="n.e164"
                            class="flex items-center justify-between rounded-md border px-3 py-2 text-sm"
                        >
                            <span>
                                {{ pretty(n.e164) }}
                                <span
                                    v-if="n.locality"
                                    class="text-muted-foreground"
                                    >· {{ n.locality }}</span
                                >
                            </span>
                            <Button
                                size="sm"
                                :disabled="busy !== null"
                                @click="pick(n.e164, true)"
                            >
                                {{
                                    busy === n.e164
                                        ? 'Setting up…'
                                        : 'Get this number'
                                }}
                            </Button>
                        </li>
                    </ul>
                    <div
                        v-else-if="searched && !message"
                        class="text-sm text-muted-foreground"
                    >
                        No numbers found. Try another area code.
                    </div>
                </div>
            </div>

            <div
                v-if="!free.length && !canBuy"
                class="text-sm text-muted-foreground"
            >
                No numbers are available right now. Please contact support.
            </div>
            <div v-if="message" class="text-sm text-destructive">
                {{ message }}
            </div>
        </template>

        <Dialog v-model:open="askAnother">
            <DialogContent class="sm:max-w-md">
                <div class="pr-8">
                    <DialogTitle>Get {{ another }} too?</DialogTitle>
                    <DialogDescription class="mt-1.5">
                        A number was bought a few minutes ago. Nothing new has
                        been bought yet. Each number has its own monthly charge.
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        class="mr-auto"
                        @click="askAnother = false"
                        >Cancel</Button
                    >
                    <Button type="button" @click="confirmAnother"
                        >Yes, get this number</Button
                    >
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
