<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import AppSelectionCheckbox from '@/components/AppSelectionCheckbox.vue';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/jsonRequest';
import { ChevronDown, Search, Users } from '@lucide/vue';

export interface LeadChoice {
    list_id: string;
    src: string;
    select_all: boolean;
    lead_ids: number[];
}

interface LeadList {
    list_id: string;
    src: string;
    name: string;
    source: string;
    total: number;
    ready: number;
    no_code: number;
}

interface Person {
    id: number;
    name: string | null;
    company: string | null;
    job_title: string | null;
    number: string;
    ready: boolean;
}

const model = defineModel<LeadChoice[]>({ required: true });

const lists = ref<LeadList[]>([]);
const loading = ref(true);
const error = ref('');
const search = ref('');

async function load() {
    loading.value = true;
    error.value = '';
    const res = await jsonRequest<{ lists: LeadList[] }>(
        '/ai-calling/lead-lists',
    );
    loading.value = false;

    if (res.ok) {
        lists.value = res.data.lists;
    } else {
        error.value = res.message;
    }
}

onMounted(load);

const keyOf = (l: { list_id: string; src: string }) => `${l.src}:${l.list_id}`;
const matches = (text: string, query: string) =>
    text.toLowerCase().includes(query.trim().toLowerCase());
const shown = computed(() =>
    lists.value.filter((l) => matches(`${l.name} ${l.source}`, search.value)),
);
const anyReady = computed(() => lists.value.some((l) => l.ready > 0));

const choiceFor = (l: LeadList) =>
    model.value.find((c) => keyOf(c) === keyOf(l));
const countFor = (l: LeadList) => {
    const choice = choiceFor(l);

    return !choice ? 0 : choice.select_all ? l.ready : choice.lead_ids.length;
};
const total = computed(() =>
    lists.value.reduce((sum, l) => sum + countFor(l), 0),
);

function setChoice(l: LeadList, selectAll: boolean, ids: number[]) {
    const others = model.value.filter((c) => keyOf(c) !== keyOf(l));
    model.value =
        selectAll || ids.length
            ? [
                  ...others,
                  {
                      list_id: l.list_id,
                      src: l.src,
                      select_all: selectAll,
                      lead_ids: selectAll ? [] : ids,
                  },
              ]
            : others;
}

const toggleList = (l: LeadList) => setChoice(l, !choiceFor(l)?.select_all, []);

// One list can be opened to choose people one by one.
const openKey = ref('');
const people = ref<Record<string, Person[]>>({});
const truncated = ref<Record<string, boolean>>({});
const peopleError = ref('');
const personSearch = ref('');

async function open(l: LeadList) {
    const key = keyOf(l);
    openKey.value = openKey.value === key ? '' : key;
    personSearch.value = '';
    peopleError.value = '';

    if (!openKey.value || people.value[key]) {
        return;
    }

    const query = new URLSearchParams({ list_id: l.list_id, src: l.src });
    const res = await jsonRequest<{ people: Person[]; more: boolean }>(
        `/ai-calling/lead-lists/people?${query}`,
    );

    if (res.ok) {
        people.value[key] = res.data.people;
        truncated.value[key] = res.data.more;
    } else {
        peopleError.value = res.message;
    }
}

const shownPeople = (l: LeadList) =>
    (people.value[keyOf(l)] ?? []).filter((p) =>
        matches(
            `${p.name ?? ''} ${p.company ?? ''} ${p.number}`,
            personSearch.value,
        ),
    );
const picked = (l: LeadList, p: Person) =>
    p.ready &&
    !!(choiceFor(l)?.select_all || choiceFor(l)?.lead_ids.includes(p.id));

function togglePerson(l: LeadList, p: Person) {
    const choice = choiceFor(l);
    // Unticking one person of a whole list turns it into a list of the others.
    const ids = choice?.select_all
        ? (people.value[keyOf(l)] ?? []).filter((x) => x.ready).map((x) => x.id)
        : [...(choice?.lead_ids ?? [])];
    const at = ids.indexOf(p.id);

    if (at >= 0) {
        ids.splice(at, 1);
    } else {
        ids.push(p.id);
    }

    setChoice(l, false, ids);
}

const field =
    'h-9 w-full rounded-lg border bg-background pr-3 pl-9 text-sm outline-none transition focus:border-primary focus:ring-2 focus:ring-primary/20';
</script>

<template>
    <div>
        <div
            v-if="loading"
            class="space-y-2"
            role="status"
            aria-label="Loading your lead lists"
        >
            <div
                v-for="i in 3"
                :key="i"
                class="h-14 animate-pulse rounded-xl bg-muted"
            />
        </div>

        <div v-else-if="error" role="alert" class="text-sm text-destructive">
            {{ error }}
            <Button type="button" variant="link" class="px-1" @click="load"
                >Try again</Button
            >
        </div>

        <div
            v-else-if="!lists.length"
            class="flex flex-col items-center gap-3 rounded-xl border-2 border-dashed p-6 text-center"
        >
            <Users class="size-6 text-primary" />
            <p class="text-sm font-medium">You have no lead lists yet</p>
            <Button as-child size="sm"
                ><Link href="/leads">Get leads</Link></Button
            >
        </div>

        <template v-else>
            <p
                v-if="!anyReady"
                class="mb-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm"
            >
                No list has a number we can call yet.
                <Link href="/leads" class="font-medium text-primary underline"
                    >Open a list</Link
                >
                and use Enrich to find phone numbers.
            </p>
            <div v-if="lists.length > 5" class="relative mb-2">
                <Search
                    class="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground"
                />
                <input
                    v-model="search"
                    type="search"
                    placeholder="Search lists"
                    aria-label="Search lists"
                    :class="field"
                    @keydown.enter.prevent
                />
            </div>

            <ul class="max-h-80 space-y-2 overflow-y-auto pr-1">
                <li
                    v-for="l in shown"
                    :key="keyOf(l)"
                    class="rounded-xl border transition"
                    :class="
                        countFor(l)
                            ? 'border-primary bg-primary/5'
                            : 'bg-background'
                    "
                >
                    <div class="flex items-center gap-2 p-2.5">
                        <button
                            type="button"
                            role="checkbox"
                            :aria-checked="
                                choiceFor(l)?.select_all
                                    ? true
                                    : countFor(l)
                                      ? 'mixed'
                                      : false
                            "
                            :disabled="!l.ready"
                            class="flex min-w-0 flex-1 items-center gap-3 text-left disabled:cursor-not-allowed disabled:opacity-55"
                            @click="toggleList(l)"
                        >
                            <AppSelectionCheckbox :checked="countFor(l) > 0" />
                            <span class="min-w-0 flex-1">
                                <span
                                    class="block truncate text-sm font-semibold"
                                    >{{ l.name }}</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{ l.source }} ·
                                    <template v-if="l.ready"
                                        >{{ l.ready }} of {{ l.total }} can be
                                        called</template
                                    >
                                    <template v-else-if="l.no_code"
                                        >numbers need a country code</template
                                    >
                                    <template v-else>no phone numbers</template>
                                </span>
                            </span>
                        </button>
                        <Button
                            v-if="l.ready || l.no_code"
                            type="button"
                            size="sm"
                            variant="ghost"
                            class="shrink-0 text-primary"
                            :aria-expanded="openKey === keyOf(l)"
                            @click="open(l)"
                        >
                            {{
                                countFor(l) && !choiceFor(l)?.select_all
                                    ? `${countFor(l)} chosen`
                                    : 'Choose'
                            }}
                            <ChevronDown
                                class="size-4 transition-transform"
                                :class="{ 'rotate-180': openKey === keyOf(l) }"
                            />
                        </Button>
                    </div>

                    <div v-if="openKey === keyOf(l)" class="border-t p-2.5">
                        <p
                            v-if="peopleError"
                            role="alert"
                            class="text-sm text-destructive"
                        >
                            {{ peopleError }}
                        </p>
                        <p
                            v-else-if="!people[keyOf(l)]"
                            class="text-sm text-muted-foreground"
                        >
                            Loading…
                        </p>
                        <template v-else>
                            <div class="relative mb-2">
                                <Search
                                    class="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground"
                                />
                                <input
                                    v-model="personSearch"
                                    type="search"
                                    placeholder="Search people"
                                    aria-label="Search people"
                                    :class="field"
                                    @keydown.enter.prevent
                                />
                            </div>
                            <ul class="max-h-52 overflow-y-auto">
                                <li v-for="p in shownPeople(l)" :key="p.id">
                                    <button
                                        type="button"
                                        role="checkbox"
                                        :aria-checked="picked(l, p)"
                                        :disabled="!p.ready"
                                        class="flex w-full items-center gap-3 rounded-lg px-2 py-1.5 text-left hover:bg-muted/60 disabled:cursor-not-allowed disabled:opacity-55"
                                        @click="togglePerson(l, p)"
                                    >
                                        <AppSelectionCheckbox
                                            size="sm"
                                            :checked="picked(l, p)"
                                        />
                                        <span class="min-w-0 flex-1">
                                            <span
                                                class="block truncate text-sm"
                                                >{{ p.name ?? p.number }}</span
                                            >
                                            <span
                                                v-if="p.company || p.job_title"
                                                class="block truncate text-xs text-muted-foreground"
                                                >{{
                                                    [p.job_title, p.company]
                                                        .filter(Boolean)
                                                        .join(' · ')
                                                }}</span
                                            >
                                        </span>
                                        <span
                                            class="shrink-0 text-right text-xs text-muted-foreground"
                                        >
                                            {{ p.number }}
                                            <span
                                                v-if="!p.ready"
                                                class="block text-amber-600 dark:text-amber-400"
                                                >No country code</span
                                            >
                                        </span>
                                    </button>
                                </li>
                            </ul>
                            <p
                                v-if="truncated[keyOf(l)]"
                                class="mt-2 text-xs text-muted-foreground"
                            >
                                Showing the first
                                {{ people[keyOf(l)].length }}. Tick the list to
                                add everyone.
                            </p>
                        </template>
                    </div>
                </li>
            </ul>
            <p
                class="mt-2 text-sm font-medium"
                :class="total ? 'text-primary' : 'text-muted-foreground'"
                aria-live="polite"
            >
                {{ total }} {{ total === 1 ? 'person' : 'people' }} chosen
            </p>
        </template>
    </div>
</template>
