<script setup lang="ts">
/**
 * Pull LinkedIn leads from inside the app, with the same search options
 * the browser extension offers: filters, a search URL or one profile URL.
 */
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppSelectionCheckbox from '@/components/AppSelectionCheckbox.vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { brandIconSrc } from '@/lib/brandIcons';

const props = defineProps<{
    open: boolean;
    connected: boolean;
}>();

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'saved'): void;
}>();

type Mode = 'filters' | 'url' | 'profile';

interface Place {
    id: string;
    label: string;
}

const MODES: { key: Mode; label: string }[] = [
    { key: 'filters', label: 'Search filters' },
    { key: 'url', label: 'Search URL' },
    { key: 'profile', label: 'Profile URL' },
];

const SEARCH_PATHS =
    /\/search\/results\/(people|all|companies|content)|\/sales\/search\/(people|company)|\/talent\/search/i;

const liIcon = brandIconSrc('linkedin');
const field =
    'w-full rounded-md border border-border bg-background px-3 py-2 text-sm outline-none focus:border-primary';

const mode = ref<Mode>('filters');
const listName = ref('');
const keywords = ref('');
const title = ref('');
const currentCompany = ref('');
const pastCompany = ref('');
const school = ref('');
const degree = ref('');
const limit = ref(20);
const openOnly = ref(false);
const searchUrl = ref('');
const profileUrl = ref('');
const busy = ref(false);
const error = ref('');
const needsConnection = ref(false);

const locationText = ref('');
const locationId = ref('');
const places = ref<Place[]>([]);
const placesOpen = ref(false);
const placesNote = ref('');
const highlighted = ref(0);
let placeTimer: ReturnType<typeof setTimeout> | undefined;
let placeRequest = 0;

const showConnect = computed(() => !props.connected || needsConnection.value);

// An old message must not linger once the person changes what it was about.
watch(
    [
        mode,
        listName,
        keywords,
        title,
        currentCompany,
        pastCompany,
        school,
        locationText,
        locationId,
        searchUrl,
        profileUrl,
    ],
    () => {
        error.value = '';
    },
);

onBeforeUnmount(() => clearTimeout(placeTimer));

function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function closePlaces() {
    placesOpen.value = false;
    placesNote.value = '';
}

function onLocationInput() {
    locationId.value = '';
    places.value = [];
    clearTimeout(placeTimer);
    const query = locationText.value.trim();
    const request = ++placeRequest;

    if (query.length < 2 || !props.connected) {
        closePlaces();

        return;
    }

    placeTimer = setTimeout(() => findPlaces(query, request), 280);
}

async function findPlaces(query: string, request: number) {
    placesOpen.value = true;
    placesNote.value = 'Looking up places…';

    try {
        const res = await fetch(
            `/leads/linkedin-locations?q=${encodeURIComponent(query)}`,
            {
                headers: { Accept: 'application/json' },
            },
        );
        const data = await res.json().catch(() => null);

        if (request !== placeRequest) {
            return;
        }

        if (!res.ok || !data?.ok) {
            needsConnection.value = data?.error_code === 'no_linkedin_account';
            placesNote.value =
                data?.message && res.status < 500
                    ? data.message
                    : 'Locations could not be loaded. Please try again.';

            return;
        }

        places.value = data.items;
        highlighted.value = 0;
        placesNote.value = data.items.length ? '' : 'No matching places.';
    } catch {
        if (request === placeRequest) {
            placesNote.value =
                'Locations could not be loaded. Please try again.';
        }
    }
}

function pickPlace(place: Place) {
    locationText.value = place.label;
    locationId.value = place.id;
    placeRequest++;
    closePlaces();
}

function onLocationKey(event: KeyboardEvent) {
    if (!placesOpen.value) {
        return;
    }

    if (event.key === 'Escape') {
        // Close the suggestions only, not the whole window.
        event.preventDefault();
        event.stopPropagation();
        closePlaces();

        return;
    }

    if (!places.value.length) {
        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        highlighted.value =
            (highlighted.value + step + places.value.length) %
            places.value.length;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        pickPlace(places.value[highlighted.value]);
    }
}

/** The request body, or a message saying what is still missing. */
function buildRequest(): Record<string, unknown> | string {
    const name = listName.value.trim();

    if (!name) {
        return 'Give this list a name.';
    }

    if (mode.value === 'url') {
        const url = searchUrl.value.trim();

        if (!url) {
            return 'Paste a LinkedIn search URL.';
        }

        if (!/linkedin\.com/i.test(url) || !SEARCH_PATHS.test(url)) {
            return 'That is not a LinkedIn search page. Run a people search on LinkedIn (or Sales Navigator) and copy the address.';
        }

        return { audience_name: name, linkedin_url: url, limit: limit.value };
    }

    if (mode.value === 'profile') {
        const url = profileUrl.value.trim();

        if (!/linkedin\.com\/in\/[^/?#\s]+/i.test(url)) {
            return 'Paste a profile link that looks like linkedin.com/in/username.';
        }

        return { audience_name: name, profile_url: url };
    }

    if (locationText.value.trim() && !locationId.value) {
        return 'Pick a location from the list. Typing it alone is not enough.';
    }

    const filters = {
        keywords: keywords.value.trim(),
        title: title.value.trim(),
        current_company: currentCompany.value.trim(),
        past_company: pastCompany.value.trim(),
        school: school.value.trim(),
        location: locationId.value,
    };

    if (!Object.values(filters).some(Boolean)) {
        return 'Add at least one of keywords, job title, company, school or location.';
    }

    return {
        audience_name: name,
        ...Object.fromEntries(
            Object.entries(filters).filter(([, value]) => value),
        ),
        ...(degree.value ? { network_depths: [degree.value] } : {}),
        open_link: openOnly.value,
        limit: limit.value,
    };
}

function reset() {
    listName.value =
        keywords.value =
        title.value =
        currentCompany.value =
        pastCompany.value =
        school.value =
            '';
    locationText.value =
        locationId.value =
        degree.value =
        searchUrl.value =
        profileUrl.value =
            '';
    limit.value = 20;
    openOnly.value = false;
    mode.value = 'filters';
}

async function submit() {
    if (busy.value || !props.connected) {
        return;
    }

    error.value = '';
    const body = buildRequest();

    if (typeof body === 'string') {
        error.value = body;

        return;
    }

    busy.value = true;
    const fallback =
        'The LinkedIn search could not be completed. Please try again.';

    try {
        const res = await fetch('/leads/search-linkedin', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
                Accept: 'application/json',
            },
            body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => null);

        if (res.status === 419) {
            error.value =
                'Your session expired. Refresh the page and try again.';

            return;
        }

        if (!res.ok || !data?.ok) {
            needsConnection.value = data?.error_code === 'no_linkedin_account';
            error.value =
                data?.message && res.status < 500 ? data.message : fallback;

            return;
        }

        reset();
        emit('saved');

        // Only jump to the new list if the person is still waiting on this window.
        if (props.open && data.redirect) {
            emit('update:open', false);
            window.location.href = data.redirect;
        }
    } catch {
        error.value = fallback;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle class="inline-flex items-center gap-2">
                    <img :src="liIcon" alt="" class="h-5 w-5" />
                    Find LinkedIn leads
                </DialogTitle>
                <DialogDescription>
                    Search LinkedIn from here and save the results as a lead
                    list. No browser extension needed.
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="showConnect"
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2.5 text-sm"
            >
                <span>Connect your LinkedIn account to search for leads.</span>
                <Button as-child size="sm">
                    <Link href="/integrations">Connect LinkedIn</Link>
                </Button>
            </div>

            <div
                class="grid grid-cols-3 gap-1 rounded-lg bg-muted p-1"
                role="tablist"
            >
                <button
                    v-for="item in MODES"
                    :key="item.key"
                    type="button"
                    role="tab"
                    :aria-selected="mode === item.key"
                    class="rounded-md px-2 py-1.5 text-xs font-medium transition-colors sm:text-sm"
                    :class="
                        mode === item.key
                            ? 'bg-background text-foreground shadow-sm'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="mode = item.key"
                >
                    {{ item.label }}
                </button>
            </div>

            <form
                class="flex flex-col gap-3"
                novalidate
                @submit.prevent="submit"
            >
                <label class="flex flex-col gap-1 text-sm font-medium">
                    List name
                    <input
                        v-model="listName"
                        type="text"
                        maxlength="120"
                        placeholder="e.g. Founders in Lagos"
                        :class="field"
                        class="font-normal"
                    />
                </label>

                <template v-if="mode === 'filters'">
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        Keywords
                        <input
                            v-model="keywords"
                            type="text"
                            maxlength="255"
                            placeholder="e.g. video editor"
                            :class="field"
                            class="font-normal"
                        />
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="flex flex-col gap-1 text-sm font-medium">
                            Job title
                            <input
                                v-model="title"
                                type="text"
                                maxlength="255"
                                placeholder="e.g. Marketing Manager"
                                :class="field"
                                class="font-normal"
                            />
                        </label>
                        <label class="flex flex-col gap-1 text-sm font-medium">
                            Current company
                            <input
                                v-model="currentCompany"
                                type="text"
                                maxlength="255"
                                placeholder="e.g. Google"
                                :class="field"
                                class="font-normal"
                            />
                        </label>
                        <label class="flex flex-col gap-1 text-sm font-medium">
                            Past company
                            <input
                                v-model="pastCompany"
                                type="text"
                                maxlength="255"
                                placeholder="e.g. Microsoft"
                                :class="field"
                                class="font-normal"
                            />
                        </label>
                        <label class="flex flex-col gap-1 text-sm font-medium">
                            School
                            <input
                                v-model="school"
                                type="text"
                                maxlength="255"
                                placeholder="e.g. University of Lagos"
                                :class="field"
                                class="font-normal"
                            />
                        </label>
                    </div>
                    <div class="relative flex flex-col gap-1">
                        <label for="li-location" class="text-sm font-medium"
                            >Location</label
                        >
                        <input
                            id="li-location"
                            v-model="locationText"
                            type="text"
                            maxlength="200"
                            autocomplete="off"
                            role="combobox"
                            :aria-expanded="placesOpen"
                            placeholder="Start typing, then pick from the list"
                            :class="field"
                            @input="onLocationInput"
                            @keydown="onLocationKey"
                            @blur="closePlaces"
                        />
                        <div
                            v-if="placesOpen"
                            class="absolute top-full right-0 left-0 z-20 mt-1 max-h-48 overflow-y-auto rounded-md border border-border bg-popover p-1 text-popover-foreground shadow-lg"
                            role="listbox"
                        >
                            <p
                                v-if="placesNote"
                                class="px-2 py-1.5 text-xs text-muted-foreground"
                            >
                                {{ placesNote }}
                            </p>
                            <button
                                v-for="(place, index) in places"
                                :key="place.id"
                                type="button"
                                role="option"
                                :aria-selected="index === highlighted"
                                class="block w-full rounded px-2 py-1.5 text-left text-sm"
                                :class="
                                    index === highlighted
                                        ? 'bg-accent text-accent-foreground'
                                        : ''
                                "
                                @mouseenter="highlighted = index"
                                @mousedown.prevent="pickPlace(place)"
                            >
                                {{ place.label }}
                            </button>
                        </div>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="flex flex-col gap-1 text-sm font-medium">
                            Connection degree
                            <AppSelect
                                v-model="degree"
                                aria-label="Connection degree"
                                class="w-full font-normal"
                            >
                                <option value="">Any</option>
                                <option value="F">1st</option>
                                <option value="S">2nd</option>
                                <option value="O">3rd+</option>
                            </AppSelect>
                        </div>
                        <div class="flex flex-col gap-1 text-sm font-medium">
                            Number of leads
                            <AppSelect
                                v-model="limit"
                                aria-label="Number of leads"
                                class="w-full font-normal"
                            >
                                <option :value="10">10</option>
                                <option :value="20">20</option>
                                <option :value="50">50</option>
                                <option :value="100">100</option>
                            </AppSelect>
                        </div>
                    </div>
                    <button
                        type="button"
                        role="checkbox"
                        :aria-checked="openOnly"
                        class="inline-flex items-center gap-2 self-start text-sm"
                        @click="openOnly = !openOnly"
                    >
                        <AppSelectionCheckbox :checked="openOnly" />
                        Open to connect only
                    </button>
                </template>

                <template v-else-if="mode === 'url'">
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        LinkedIn search URL
                        <input
                            v-model="searchUrl"
                            type="url"
                            maxlength="2048"
                            placeholder="https://www.linkedin.com/search/results/people/?keywords=…"
                            :class="field"
                            class="font-normal"
                        />
                        <span class="text-xs font-normal text-muted-foreground">
                            Run a search on LinkedIn or Sales Navigator, set
                            your filters there, then copy the address of the
                            results page.
                        </span>
                    </label>
                    <div class="flex flex-col gap-1 text-sm font-medium">
                        Number of leads
                        <AppSelect
                            v-model="limit"
                            aria-label="Number of leads"
                            class="w-full font-normal sm:w-40"
                        >
                            <option :value="10">10</option>
                            <option :value="20">20</option>
                            <option :value="50">50</option>
                            <option :value="100">100</option>
                        </AppSelect>
                    </div>
                </template>

                <label v-else class="flex flex-col gap-1 text-sm font-medium">
                    LinkedIn profile URL
                    <input
                        v-model="profileUrl"
                        type="url"
                        maxlength="2048"
                        placeholder="https://www.linkedin.com/in/username"
                        :class="field"
                        class="font-normal"
                    />
                    <span class="text-xs font-normal text-muted-foreground"
                        >Saves this one person to the list.</span
                    >
                </label>

                <p
                    v-if="error"
                    class="text-sm text-red-600 dark:text-red-400"
                    role="alert"
                >
                    {{ error }}
                </p>
                <p v-else-if="busy" class="text-xs text-muted-foreground">
                    Larger lists can take a minute. Keep this window open.
                </p>

                <div class="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        type="button"
                        @click="emit('update:open', false)"
                        >Cancel</Button
                    >
                    <Button type="submit" :disabled="busy || !connected">
                        {{ busy ? 'Searching…' : 'Search & save' }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
