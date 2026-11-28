<script setup lang="ts">
import AppSelect from '@/components/ui/AppSelect.vue';
import { router } from '@inertiajs/vue3';
import { Phone } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';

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

async function getJson(url: string) {
    const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    return res.json();
}

async function load() {
    loading.value = true;
    try {
        const data = await getJson('/ai-calling/numbers/free');
        free.value = data.numbers ?? [];
        canBuy.value = data.can_buy ?? false;
        message.value = data.message ?? '';
        showNew.value = free.value.length === 0 && canBuy.value;
    } catch {
        message.value = 'We could not load numbers right now. Please try again.';
    } finally {
        loading.value = false;
    }
}

async function search() {
    searching.value = true;
    message.value = '';
    try {
        const q = new URLSearchParams({ country: country.value, ...(areaCode.value ? { area_code: areaCode.value } : {}) });
        const data = await getJson(`/ai-calling/numbers/search?${q}`);
        results.value = data.numbers ?? [];
        message.value = data.message ?? '';
        searched.value = true;
    } catch {
        message.value = 'We could not search for numbers right now. Please try again.';
    } finally {
        searching.value = false;
    }
}

function pick(e164: string, isNew: boolean) {
    busy.value = e164;
    router.post(isNew ? '/ai-calling/numbers/buy' : '/ai-calling/numbers', isNew ? { e164, country: country.value } : { e164 }, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = null;
            load();
        },
    });
}

const pretty = (e164: string) => e164;

onMounted(() => {
    if (!props.disabled) load();
    else loading.value = false;
});
</script>

<template>
    <div class="space-y-3">
        <div v-if="loading" class="text-sm text-muted-foreground">Looking for numbers…</div>

        <template v-else>
            <div v-if="free.length">
                <div class="mb-2 text-sm font-medium">Pick a number</div>
                <ul class="space-y-2">
                    <li v-for="n in free" :key="n.e164" class="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                        <span class="flex items-center gap-2"><Phone class="size-4 text-muted-foreground" /> {{ pretty(n.e164) }}</span>
                        <Button size="sm" :disabled="busy !== null" @click="pick(n.e164, false)">
                            {{ busy === n.e164 ? 'Setting up…' : 'Use this number' }}
                        </Button>
                    </li>
                </ul>
            </div>

            <div v-if="canBuy">
                <button v-if="free.length && !showNew" type="button" class="text-sm font-medium text-primary underline-offset-2 hover:underline" @click="showNew = true">
                    Get a different number
                </button>

                <div v-if="showNew" class="space-y-3">
                    <div class="text-sm font-medium">{{ free.length ? 'Get a different number' : 'Get a phone number' }}</div>
                    <p class="text-xs text-muted-foreground">Choose where your calls should come from. Leads are more likely to pick up a local number.</p>
                    <form class="flex flex-wrap gap-2" @submit.prevent="search">
                        <AppSelect v-model="country" class="h-9 rounded-md border bg-background px-3 text-sm">
                            <option v-for="c in countries" :key="c.code" :value="c.code">{{ c.name }}</option>
                        </AppSelect>
                        <input v-model="areaCode" placeholder="Area code (optional)" class="h-9 w-44 rounded-md border bg-background px-3 text-sm" />
                        <Button type="submit" variant="outline" :disabled="searching">{{ searching ? 'Searching…' : 'Find numbers' }}</Button>
                    </form>

                    <ul v-if="results.length" class="space-y-2">
                        <li v-for="n in results" :key="n.e164" class="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                            <span>
                                {{ pretty(n.e164) }}
                                <span v-if="n.locality" class="text-muted-foreground">· {{ n.locality }}</span>
                            </span>
                            <Button size="sm" :disabled="busy !== null" @click="pick(n.e164, true)">
                                {{ busy === n.e164 ? 'Setting up…' : 'Get this number' }}
                            </Button>
                        </li>
                    </ul>
                    <div v-else-if="searched && !message" class="text-sm text-muted-foreground">No numbers found. Try another area code.</div>
                </div>
            </div>

            <div v-if="!free.length && !canBuy" class="text-sm text-muted-foreground">No numbers are available right now. Please contact support.</div>
            <div v-if="message" class="text-sm text-destructive">{{ message }}</div>
        </template>
    </div>
</template>
