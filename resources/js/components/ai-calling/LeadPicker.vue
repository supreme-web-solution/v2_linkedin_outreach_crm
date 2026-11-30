<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppSelectionCheckbox from '@/components/AppSelectionCheckbox.vue';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/jsonRequest';
import { ChevronDown, Search, Users } from '@lucide/vue';

export interface LeadChoice {
    list_id: string;
    src: string;
    select_all: boolean;
    lead_ids: number[];
    /** People unticked from a whole list, who may be on pages not loaded yet. */
    excluded_ids: number[];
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

// Lists arrive a page at a time, and searching asks the server.
const lists = ref<LeadList[]>([]);
const page = ref(1);
const moreLists = ref(false);
const loading = ref(true);
const loadingMore = ref(false);
const error = ref('');
const search = ref('');
// Totals across all your lists, for the "how many can we call" summary.
interface LeadSummary {
    total: number;
    ready: number;
    no_code: number;
    without_number: number;
}
const summary = ref<LeadSummary | null>(null);
// Every list seen so far, so choices still count while a search hides them.
const known = ref<Record<string, LeadList>>({});
// Only the answer to the latest question is used.
let listRound = 0;

const keyOf = (l: { list_id: string; src: string }) => `${l.src}:${l.list_id}`;

async function load(next = 1) {
    const round = ++listRound;
    loadingMore.value = true;
    error.value = '';
    const query = new URLSearchParams({
        search: search.value.trim(),
        page: String(next),
    });
    const res = await jsonRequest<{
        lists: LeadList[];
        more: boolean;
        summary?: LeadSummary;
    }>(`/ai-calling/lead-lists?${query}`);

    if (round !== listRound) {
        return;
    }

    loading.value = false;
    loadingMore.value = false;

    if (!res.ok) {
        error.value = res.message;

        return;
    }

    lists.value =
        next === 1 ? res.data.lists : [...lists.value, ...res.data.lists];
    page.value = next;
    moreLists.value = res.data.more;
    if (res.data.summary) {
        summary.value = res.data.summary;
    }

    for (const l of res.data.lists) {
        known.value[keyOf(l)] = l;
    }
}

onMounted(() => load());

let listTimer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(listTimer);
    listTimer = setTimeout(() => load(), 300);
});

const searchable = computed(
    () => !!search.value || moreLists.value || lists.value.length > 5,
);
const noneReady = computed(
    () =>
        !search.value &&
        !moreLists.value &&
        !lists.value.some((l) => l.ready > 0),
);

const choiceFor = (l: LeadList) =>
    model.value.find((c) => keyOf(c) === keyOf(l));
const countFor = (l: LeadList) => {
    const choice = choiceFor(l);

    if (!choice) {
        return 0;
    }

    return choice.select_all
        ? Math.max(0, l.ready - choice.excluded_ids.length)
        : choice.lead_ids.length;
};
const total = computed(() =>
    model.value.reduce((sum, c) => {
        const list = known.value[keyOf(c)];

        return sum + (list ? countFor(list) : c.lead_ids.length);
    }, 0),
);
const partly = (l: LeadList) => {
    const choice = choiceFor(l);

    return !!choice && (!choice.select_all || choice.excluded_ids.length > 0);
};

function setChoice(
    l: LeadList,
    selectAll: boolean,
    ids: number[],
    excluded: number[] = [],
) {
    const others = model.value.filter((c) => keyOf(c) !== keyOf(l));
    const nobody = selectAll ? excluded.length >= l.ready : !ids.length;
    model.value = nobody
        ? others
        : [
              ...others,
              {
                  list_id: l.list_id,
                  src: l.src,
                  select_all: selectAll,
                  lead_ids: selectAll ? [] : ids,
                  excluded_ids: selectAll ? excluded : [],
              },
          ];
}

const toggleList = (l: LeadList) => setChoice(l, !choiceFor(l)?.select_all, []);

// One list can be opened to choose people one by one, a page at a time.
const openKey = ref('');
const openList = ref<LeadList>();
const people = ref<Person[]>([]);
const after = ref<number | null>(null);
const loadingPeople = ref(false);
const peopleError = ref('');
const personSearch = ref('');
let peopleRound = 0;

async function loadPeople(from = 0) {
    const l = openList.value;

    if (!l) {
        return;
    }

    const round = ++peopleRound;
    loadingPeople.value = true;
    peopleError.value = '';
    const query = new URLSearchParams({
        list_id: l.list_id,
        src: l.src,
        search: personSearch.value.trim(),
        after: String(from),
    });
    const res = await jsonRequest<{ people: Person[]; next: number | null }>(
        `/ai-calling/lead-lists/people?${query}`,
    );

    if (round !== peopleRound) {
        return;
    }

    loadingPeople.value = false;

    if (!res.ok) {
        peopleError.value = res.message;

        return;
    }

    people.value = from
        ? [...people.value, ...res.data.people]
        : res.data.people;
    after.value = res.data.next;
}

let personTimer: ReturnType<typeof setTimeout> | undefined;

function open(l: LeadList) {
    const key = keyOf(l);
    openKey.value = openKey.value === key ? '' : key;
    openList.value = openKey.value ? l : undefined;
    clearTimeout(personTimer);
    personSearch.value = '';
    peopleError.value = '';
    people.value = [];
    after.value = null;
    loadPeople();
}

function searchPeople() {
    clearTimeout(personTimer);
    peopleRound++;
    loadingPeople.value = true;
    personTimer = setTimeout(() => loadPeople(), 300);
}

onBeforeUnmount(() => {
    clearTimeout(listTimer);
    clearTimeout(personTimer);
});

const picked = (l: LeadList, p: Person) => {
    const choice = choiceFor(l);

    if (!p.ready || !choice) {
        return false;
    }

    return choice.select_all
        ? !choice.excluded_ids.includes(p.id)
        : choice.lead_ids.includes(p.id);
};

const toggled = (ids: number[], id: number) =>
    ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id];

function togglePerson(l: LeadList, p: Person) {
    const choice = choiceFor(l);

    if (choice?.select_all) {
        setChoice(l, true, [], toggled(choice.excluded_ids, p.id));
    } else {
        setChoice(l, false, toggled(choice?.lead_ids ?? [], p.id));
    }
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

        <div
            v-else-if="error && !lists.length"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ error }}
            <Button type="button" variant="link" class="px-1" @click="load()"
                >Try again</Button
            >
        </div>

        <div
            v-else-if="!lists.length && !search"
            class="flex flex-col items-center gap-3 rounded-xl border-2 border-dashed p-6 text-center"
        >
            <Users class="size-6 text-primary" />
            <p class="text-sm font-medium">You have no lead lists yet</p>
            <Button as-child size="sm"
                ><Link href="/leads">Get leads</Link></Button
            >
        </div>

        <template v-else>
            <div
                v-if="summary && summary.total > 0"
                class="mb-3 space-y-2 rounded-xl border bg-muted/30 p-3"
            >
                <p class="text-sm font-semibold">
                    {{ summary.ready.toLocaleString() }} of
                    {{ summary.total.toLocaleString() }} people have a number
                    you can call
                </p>
                <div class="h-2 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full bg-primary"
                        :style="{
                            width: `${Math.round((summary.ready / summary.total) * 100)}%`,
                        }"
                    />
                </div>
                <p class="text-xs text-muted-foreground">
                    <template v-if="summary.without_number > 0"
                        >{{ summary.without_number.toLocaleString() }} have no
                        number yet.
                    </template>
                    <template v-if="summary.no_code > 0"
                        >{{ summary.no_code.toLocaleString() }} numbers need a
                        country code.
                    </template>
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button as-child size="sm" variant="outline"
                        ><Link href="/leads">Find more numbers</Link></Button
                    >
                    <Button
                        v-if="summary.without_number > 0"
                        as-child
                        size="sm"
                        variant="ghost"
                        ><Link href="/outreach"
                            >Message the rest first</Link
                        ></Button
                    >
                </div>
            </div>

            <p
                v-if="noneReady"
                class="mb-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm"
            >
                No list has a number we can call yet.
                <Link href="/leads" class="font-medium text-primary underline"
                    >Open a list</Link
                >
                and choose Find phone numbers.
            </p>
            <div v-if="searchable" class="relative mb-2">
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
                    v-for="l in lists"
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
                                !countFor(l)
                                    ? false
                                    : partly(l)
                                      ? 'mixed'
                                      : true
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
                            {{ partly(l) ? `${countFor(l)} chosen` : 'Choose' }}
                            <ChevronDown
                                class="size-4 transition-transform"
                                :class="{ 'rotate-180': openKey === keyOf(l) }"
                            />
                        </Button>
                    </div>

                    <div v-if="openKey === keyOf(l)" class="border-t p-2.5">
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
                                @input="searchPeople"
                                @keydown.enter.prevent
                            />
                        </div>
                        <ul class="max-h-52 overflow-y-auto">
                            <li v-for="p in people" :key="p.id">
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
                                        <span class="block truncate text-sm">{{
                                            p.name ?? p.number
                                        }}</span>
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
                            <li v-if="after && !loadingPeople">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="mt-1 w-full"
                                    @click="loadPeople(after)"
                                    >Load more people</Button
                                >
                            </li>
                        </ul>
                        <p
                            v-if="peopleError"
                            role="alert"
                            class="text-sm text-destructive"
                        >
                            {{ peopleError }}
                            <Button
                                type="button"
                                variant="link"
                                class="px-1"
                                @click="loadPeople(after ?? 0)"
                                >Try again</Button
                            >
                        </p>
                        <p
                            v-else-if="loadingPeople"
                            role="status"
                            class="py-1 text-sm text-muted-foreground"
                        >
                            Loading…
                        </p>
                        <p
                            v-else-if="!people.length"
                            class="py-1 text-sm text-muted-foreground"
                        >
                            Nobody found.
                        </p>
                    </div>
                </li>
                <li v-if="!lists.length" class="text-sm text-muted-foreground">
                    No list matches.
                </li>
                <li v-if="moreLists">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        class="w-full"
                        :disabled="loadingMore"
                        @click="load(page + 1)"
                        >{{
                            loadingMore ? 'Loading…' : 'Load more lists'
                        }}</Button
                    >
                </li>
            </ul>
            <p v-if="error" role="alert" class="mt-2 text-sm text-destructive">
                {{ error }}
            </p>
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
