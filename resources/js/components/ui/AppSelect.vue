<script setup lang="ts">
/**
 * Drop-in replacement for a native <select>.
 * Keeps the same markup (<AppSelect v-model="x"><option value="a">A</option></AppSelect>)
 * but renders the app's styled dropdown instead of the browser's default one.
 */
import { Comment, Fragment, Text, useAttrs, useSlots } from 'vue';
import type { VNode } from 'vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

defineOptions({ inheritAttrs: false });

const props = defineProps<{
    modelValue?: unknown;
    /** Used by `:value="x" @change="..."` style bindings. */
    value?: unknown;
    disabled?: boolean | string;
    placeholder?: string;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: unknown): void;
    (e: 'change', event: { target: { value: string }; currentTarget: { value: string } }): void;
}>();

const slots = useSlots();
const attrs = useAttrs();

interface Opt {
    key: string;
    value: unknown;
    label: string;
    disabled: boolean;
    selected: boolean;
}

const EMPTY = '__empty__';
const toKey = (v: unknown) => (v === null || v === undefined || v === '' ? EMPTY : String(v));

function text(children: unknown): string {
    if (children === null || children === undefined || typeof children === 'boolean') return '';
    if (typeof children === 'string' || typeof children === 'number') return String(children);
    if (Array.isArray(children)) return children.map((c) => (c && typeof c === 'object' && 'children' in c ? text((c as VNode).children) : text(c))).join('');
    return '';
}

function collect(nodes: VNode[], out: Opt[] = []): Opt[] {
    for (const node of nodes) {
        if (node.type === Comment) continue;
        if (node.type === Fragment || node.type === 'optgroup') {
            collect((Array.isArray(node.children) ? node.children : []) as VNode[], out);
        } else if (node.type === 'option') {
            const p = (node.props ?? {}) as Record<string, unknown>;
            const label = text(node.children).trim();
            const value = 'value' in p ? p.value : label;
            out.push({
                key: toKey(value),
                value,
                label,
                disabled: p.disabled !== undefined && p.disabled !== false,
                selected: p.selected !== undefined && p.selected !== false,
            });
        } else if (node.type === Text) {
            continue;
        }
    }

    return out;
}

const options = () => collect(slots.default?.() ?? []);

function current(opts: Opt[]): string {
    const given = props.modelValue !== undefined ? props.modelValue : props.value;
    if (given !== undefined) return toKey(given);
    const marked = opts.find((o) => o.selected);

    return marked ? marked.key : '';
}

function onUpdate(key: unknown, opts: Opt[]) {
    const opt = opts.find((o) => o.key === key);
    if (!opt) return;
    emit('update:modelValue', opt.value);
    const str = opt.value === null || opt.value === undefined ? '' : String(opt.value);
    emit('change', { target: { value: str }, currentTarget: { value: str } });
}
</script>

<template>
    <Select
        :model-value="current(options())"
        :disabled="disabled !== undefined && disabled !== false"
        @update:model-value="(k) => onUpdate(k, options())"
    >
        <SelectTrigger class="w-auto min-w-[8rem]" v-bind="attrs">
            <SelectValue :placeholder="placeholder ?? 'Select'" />
        </SelectTrigger>
        <SelectContent>
            <SelectItem v-for="o in options()" :key="o.key" :value="o.key" :disabled="o.disabled">{{ o.label || '—' }}</SelectItem>
        </SelectContent>
    </Select>
</template>
