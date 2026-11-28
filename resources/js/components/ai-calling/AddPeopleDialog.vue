<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ConsentFields from '@/components/ai-calling/ConsentFields.vue';
import LeadPicker from '@/components/ai-calling/LeadPicker.vue';
import type { LeadChoice } from '@/components/ai-calling/LeadPicker.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { FileUp, Upload, UserPlus, Users } from '@lucide/vue';

const props = defineProps<{
    campaign: { id: number; name: string } | null;
}>();
const open = defineModel<boolean>('open', { required: true });

const tab = ref<'leads' | 'file'>('leads');

const form = useForm({
    lists: [] as LeadChoice[],
    consent_status: '',
    consent_evidence: '',
    consent_confirmed: false,
});

const csvHeader =
    'name,phone,company,job_title,country,timezone,consent_status,consent_source,consent_evidence\n';
const csv = ref(csvHeader);
const fileName = ref('');
const uploading = ref(false);

// Every opening starts clean, so one campaign's choice never carries to another.
watch(open, (isOpen) => {
    if (isOpen) {
        form.reset();
        form.clearErrors();
        tab.value = 'leads';
        csv.value = csvHeader;
        fileName.value = '';
    }
});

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
    if (!props.campaign) {
        return;
    }

    router.post(
        `/ai-calling/campaigns/${props.campaign.id}/contacts`,
        { csv: csv.value },
        {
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
        fileName.value = f.name;
        f.text().then((t) => (csv.value = t));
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
                <div v-show="tab === 'leads'" class="space-y-4">
                    <LeadPicker v-if="open" v-model="form.lists" />
                    <ConsentFields
                        v-if="form.lists.length"
                        v-model:status="form.consent_status"
                        v-model:evidence="form.consent_evidence"
                        v-model:confirmed="form.consent_confirmed"
                    />
                </div>

                <div v-show="tab === 'file'" class="space-y-3">
                    <p class="text-sm text-muted-foreground">
                        Only rows marked
                        <code class="rounded bg-muted px-1">opted_in</code> or
                        <code class="rounded bg-muted px-1"
                            >callback_requested</code
                        >
                        <strong>with</strong> a consent note are called. Numbers
                        need a country code.
                    </p>
                    <label
                        class="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed p-6 text-center transition focus-within:border-primary hover:border-primary hover:bg-primary/5"
                    >
                        <FileUp class="size-6 text-primary" />
                        <span class="text-sm font-medium">{{
                            fileName || 'Choose a CSV file'
                        }}</span>
                        <input
                            type="file"
                            accept=".csv,text/csv"
                            class="sr-only"
                            @change="readFile"
                        />
                    </label>
                    <textarea
                        v-model="csv"
                        rows="5"
                        aria-label="Contacts as CSV"
                        class="w-full rounded-lg border bg-background p-3 font-mono text-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20"
                    />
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
                        :disabled="csv.trim() === csvHeader.trim() || uploading"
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
