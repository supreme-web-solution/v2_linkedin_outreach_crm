<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import LeadPicker from '@/components/ai-calling/LeadPicker.vue';
import type { LeadChoice } from '@/components/ai-calling/LeadPicker.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { FileDown, FileUp, Upload, UserPlus, Users } from '@lucide/vue';

const props = defineProps<{
    campaign: { id: number; name: string } | null;
}>();
const open = defineModel<boolean>('open', { required: true });

const tab = ref<'leads' | 'file'>('leads');

const form = useForm({
    lists: [] as LeadChoice[],
});

const csvColumns = [
    'name',
    'phone',
    'company',
    'job_title',
    'country',
    'timezone',
];
const sampleRows = [
    ['Sarah Mitchell', '447911123456', 'Brightline', 'Founder', 'GB', 'Europe/London'],
    ['Daniel Tremblay', '14165550132', 'Northwind', 'Sales Director', 'CA', 'America/Toronto'],
];

const csv = ref('');
const selectedFile = ref<File | null>(null);
const fileName = ref('');
const uploading = ref(false);

// The people in the chosen file, read so the user can check them before importing.
const previewRows = computed(() => {
    const [header = '', ...lines] = csv.value
        .split(/\r?\n/)
        .filter((line) => line.trim() !== '');
    const columns = header.split(',').map((c) => c.trim().toLowerCase());

    return lines.map((line) => {
        const values = line.split(',').map((v) => v.trim());

        return {
            name: values[columns.indexOf('name')] ?? '',
            phone: values[columns.indexOf('phone')] ?? '',
        };
    });
});

// Every opening starts clean, so one campaign's choice never carries to another.
watch(open, (isOpen) => {
    if (isOpen) {
        form.reset();
        form.clearErrors();
        tab.value = 'leads';
        csv.value = '';
        selectedFile.value = null;
        fileName.value = '';
    }
});

function downloadTemplate() {
    const text = [csvColumns, ...sampleRows]
        .map((row) => row.join(','))
        .join('\n') + '\n';
    const url = URL.createObjectURL(new Blob([text], { type: 'text/csv' }));
    const link = document.createElement('a');

    link.href = url;
    link.download = 'ai-calling-contacts-template.csv';
    link.click();
    URL.revokeObjectURL(url);
}

function addLeads() {
    if (!props.campaign) {
        return;
    }

    form.post(`/ai-calling/campaigns/${props.campaign.id}/leads`, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

function importCsv() {
    if (!props.campaign || !selectedFile.value) {
        return;
    }

    // The file goes up as it is, so CSV, Excel and OpenDocument are all read by the server.
    router.post(
        `/ai-calling/campaigns/${props.campaign.id}/contacts`,
        { file: selectedFile.value },
        {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => (uploading.value = true),
            onFinish: () => (uploading.value = false),
            onSuccess: () => (open.value = false),
        },
    );
}

function readFile(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0];

    if (f) {
        selectedFile.value = f;
        fileName.value = f.name;
        csv.value = '';
        // Only CSV can be previewed here. Excel and OpenDocument files are checked on import.
        if (/\.(csv|txt)$/i.test(f.name)) {
            f.text().then((t) => (csv.value = t));
        }
    }
}

const tabs = [
    { value: 'leads', label: 'From my leads', icon: Users },
    { value: 'file', label: 'Upload a file', icon: FileUp },
] as const;
</script>

<template>
    <Dialog
        :open="open"
        @update:open="
            (value) => !form.processing && !uploading && (open = value)
        "
    >
        <DialogContent
            class="flex max-h-[90vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
        >
            <div class="border-b p-5 pr-12">
                <DialogTitle>Add people to {{ campaign?.name }}</DialogTitle>
                <DialogDescription class="mt-1.5">
                    The campaign calls only the people you add.
                </DialogDescription>
                <div role="tablist" class="mt-3 flex gap-2">
                    <button
                        v-for="t in tabs"
                        :key="t.value"
                        type="button"
                        role="tab"
                        :aria-selected="tab === t.value"
                        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap transition"
                        :class="
                            tab === t.value
                                ? 'bg-primary text-primary-foreground shadow-sm'
                                : 'bg-muted text-foreground/70 hover:text-foreground'
                        "
                        @click="tab = t.value"
                    >
                        <component :is="t.icon" class="size-4" /> {{ t.label }}
                    </button>
                </div>
            </div>

            <div class="min-h-0 overflow-y-auto p-5">
                <div v-show="tab === 'leads'">
                    <LeadPicker v-if="open" v-model="form.lists" />
                </div>

                <div v-show="tab === 'file'" class="space-y-4">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p class="text-sm text-muted-foreground">
                            Fill in our template, then upload it as CSV, Excel
                            or OpenDocument. Start each phone number with its
                            country code, like 44 for the UK or 1 for Canada.
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="downloadTemplate"
                        >
                            <FileDown class="size-4" /> Download template
                        </Button>
                    </div>

                    <div class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-muted/50">
                                <tr>
                                    <th
                                        v-for="c in csvColumns"
                                        :key="c"
                                        class="px-3 py-2 font-semibold whitespace-nowrap"
                                    >
                                        {{ c }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(row, i) in sampleRows"
                                    :key="i"
                                    class="border-t"
                                >
                                    <td
                                        v-for="(value, j) in row"
                                        :key="j"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ value }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p
                            class="border-t bg-muted/30 px-3 py-2 text-xs text-muted-foreground"
                        >
                            Example rows. <strong>phone</strong> is required.
                            Leave any other column blank if you don't have it.
                        </p>
                    </div>

                    <label
                        class="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed p-5 text-center transition focus-within:border-primary hover:border-primary hover:bg-primary/5"
                    >
                        <FileUp class="size-6 text-primary" />
                        <span class="text-sm font-medium">{{
                            fileName || 'Choose your filled-in CSV file'
                        }}</span>
                        <input
                            type="file"
                            accept=".csv,.txt,.xlsx,.xls,.ods"
                            class="sr-only"
                            @change="readFile"
                        />
                    </label>

                    <div
                        v-if="previewRows.length"
                        class="rounded-lg border p-3"
                    >
                        <p class="text-sm font-medium">
                            {{ previewRows.length }}
                            {{
                                previewRows.length === 1 ? 'person' : 'people'
                            }}
                            in this file
                        </p>
                        <table class="mt-2 w-full text-left text-xs">
                            <tbody>
                                <tr
                                    v-for="(row, i) in previewRows.slice(0, 3)"
                                    :key="i"
                                    class="border-t first:border-t-0"
                                >
                                    <td class="py-1.5 pr-3">
                                        {{ row.name || '—' }}
                                    </td>
                                    <td class="py-1.5 font-mono">
                                        {{ row.phone || '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p
                            v-if="previewRows.length > 3"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            and {{ previewRows.length - 3 }} more
                        </p>
                    </div>
                </div>
            </div>

            <div class="space-y-2 border-t p-4">
                <p
                    v-if="tab === 'leads' && Object.keys(form.errors).length"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ Object.values(form.errors)[0] }}
                </p>
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        class="mr-auto"
                        :disabled="form.processing || uploading"
                        @click="open = false"
                        >Cancel</Button
                    >
                    <Button
                        v-if="tab === 'leads'"
                        type="button"
                        :disabled="!form.lists.length || form.processing"
                        @click="addLeads"
                    >
                        <UserPlus class="size-4" />
                        {{ form.processing ? 'Adding…' : 'Add people' }}
                    </Button>
                    <Button
                        v-else
                        type="button"
                        :disabled="!selectedFile || uploading"
                        @click="importCsv"
                    >
                        <Upload class="size-4" />
                        {{ uploading ? 'Importing…' : 'Import file' }}
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
