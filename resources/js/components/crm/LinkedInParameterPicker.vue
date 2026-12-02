<script setup lang="ts">
/**
 * A search box that suggests LinkedIn's own places, companies or schools as you type,
 * so a person picks the exact one (like the browser extension) instead of guessing a name.
 */
import { ChevronDown, Loader2, Search } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';

type ParameterType = 'LOCATION' | 'COMPANY' | 'SCHOOL';

interface Option {
    id: string;
    label: string;
}

const props = defineProps<{
    type: ParameterType;
    label: string;
    placeholder: string;
    connected: boolean;
    /** What the field is called in the "no match" and error messages, e.g. "places". */
    noun: string;
}>();

const emit = defineEmits<{
    (e: 'needs-connection'): void;
}>();

const text = defineModel<string>('text', { default: '' });
const id = defineModel<string>('id', { default: '' });

const options = ref<Option[]>([]);
const open = ref(false);
const note = ref('');
const loading = ref(false);
const highlighted = ref(0);
const inputId = `li-param-${props.type.toLowerCase()}`;
let timer: ReturnType<typeof setTimeout> | undefined;
let requestNo = 0;

onBeforeUnmount(() => clearTimeout(timer));

function close() {
    open.value = false;
    note.value = '';
    loading.value = false;
}

function onInput() {
    id.value = '';
    options.value = [];
    clearTimeout(timer);
    const query = text.value.trim();
    const request = ++requestNo;

    if (query.length < 2 || !props.connected) {
        close();

        return;
    }

    timer = setTimeout(() => lookup(query, request), 280);
}

async function lookup(query: string, request: number) {
    open.value = true;
    loading.value = true;
    note.value = `Looking up ${props.noun}…`;

    try {
        const res = await fetch(
            `/leads/linkedin-locations?type=${props.type}&q=${encodeURIComponent(query)}`,
            { headers: { Accept: 'application/json' } },
        );
        const data = await res.json().catch(() => null);

        if (request !== requestNo) {
            return;
        }

        loading.value = false;

        if (!res.ok || !data?.ok) {
            if (data?.error_code === 'no_linkedin_account') {
                emit('needs-connection');
            }

            note.value =
                data?.message && res.status < 500
                    ? data.message
                    : `The ${props.noun} could not be loaded. Please try again.`;

            return;
        }

        options.value = data.items;
        highlighted.value = 0;
        note.value = data.items.length ? '' : `No matching ${props.noun}.`;
    } catch {
        if (request === requestNo) {
            loading.value = false;
            note.value = `The ${props.noun} could not be loaded. Please try again.`;
        }
    }
}

function pick(option: Option) {
    text.value = option.label;
    id.value = option.id;
    requestNo++;
    close();
}

function onKey(event: KeyboardEvent) {
    if (!open.value) {
        return;
    }

    if (event.key === 'Escape') {
        // Close the suggestions only, not the whole window.
        event.preventDefault();
        event.stopPropagation();
        close();

        return;
    }

    if (!options.value.length) {
        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        highlighted.value = (highlighted.value + step + options.value.length) % options.value.length;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        pick(options.value[highlighted.value]);
    }
}
</script>

<template>
    <div class="relative flex flex-col gap-1">
        <label :for="inputId" class="text-sm font-medium">{{ label }}</label>
        <div class="relative">
            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
            <input
                :id="inputId"
                v-model="text"
                type="text"
                maxlength="200"
                autocomplete="off"
                role="combobox"
                :aria-expanded="open"
                :placeholder="placeholder"
                class="w-full rounded-md border border-border bg-background py-2 pr-9 pl-9 text-sm font-normal outline-none focus:border-primary"
                :class="id ? 'border-primary/60' : ''"
                @input="onInput"
                @keydown="onKey"
                @blur="close"
            />
            <Loader2 v-if="loading" class="absolute top-1/2 right-3 size-4 -translate-y-1/2 animate-spin text-muted-foreground" />
            <ChevronDown v-else class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
        </div>
        <div
            v-if="open"
            class="absolute top-full right-0 left-0 z-20 mt-1 max-h-52 overflow-y-auto rounded-md border border-border bg-popover p-1 text-popover-foreground shadow-lg"
            role="listbox"
        >
            <p v-if="note" class="px-2 py-1.5 text-xs text-muted-foreground">{{ note }}</p>
            <button
                v-for="(option, index) in options"
                :key="option.id"
                type="button"
                role="option"
                :aria-selected="index === highlighted"
                class="block w-full rounded px-2 py-1.5 text-left text-sm"
                :class="index === highlighted ? 'bg-accent text-accent-foreground' : ''"
                @mouseenter="highlighted = index"
                @mousedown.prevent="pick(option)"
            >
                {{ option.label }}
            </button>
        </div>
    </div>
</template>
