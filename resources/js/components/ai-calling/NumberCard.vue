<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import StatusPill from '@/components/ai-calling/StatusPill.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Phone, PhoneForwarded, Trash2 } from '@lucide/vue';

const props = defineProps<{
    number: {
        id: number;
        e164: string;
        label: string | null;
        status: string;
        forward_to: string | null;
    };
}>();

const forwarding = ref(false);
const form = useForm({ forward_to: '' });

function openForwarding() {
    form.forward_to = props.number.forward_to ?? '';
    form.clearErrors();
    forwarding.value = true;
}

function saveForwarding(stop = false) {
    form.transform((data) => ({
        forward_to: stop ? null : data.forward_to,
    })).put(`/ai-calling/numbers/${props.number.id}/forwarding`, {
        preserveScroll: true,
        onSuccess: () => (forwarding.value = false),
    });
}

const confirming = ref(false);
const removing = ref(false);
const removeError = ref('');

function openRemove() {
    removeError.value = '';
    confirming.value = true;
}

function remove() {
    router.delete(`/ai-calling/numbers/${props.number.id}`, {
        preserveScroll: true,
        onStart: () => {
            removing.value = true;
            removeError.value = '';
        },
        onSuccess: () => (confirming.value = false),
        onError: (errors) => (removeError.value = errors.remove_number),
        onFinish: () => (removing.value = false),
    });
}
</script>

<template>
    <li class="flex flex-col rounded-xl border p-3">
        <div class="flex items-center gap-3">
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"
                ><Phone class="size-5"
            /></span>
            <div class="min-w-0 flex-1">
                <div class="font-semibold">{{ number.e164 }}</div>
                <div
                    v-if="number.label"
                    class="truncate text-xs text-muted-foreground"
                >
                    {{ number.label }}
                </div>
            </div>
            <StatusPill
                :tone="
                    number.status === 'active'
                        ? 'green'
                        : number.status === 'error'
                          ? 'red'
                          : 'amber'
                "
                :pulse="number.status !== 'error'"
            >
                {{
                    number.status === 'active'
                        ? 'Ready'
                        : number.status === 'error'
                          ? 'Contact support'
                          : 'Setting up'
                }}
            </StatusPill>
        </div>

        <p
            v-if="number.status === 'active'"
            class="mt-3 flex items-center gap-2 text-xs text-muted-foreground"
        >
            <PhoneForwarded class="size-4 shrink-0" />
            <span v-if="number.forward_to"
                >Callbacks ring
                <span class="font-medium whitespace-nowrap text-foreground">{{
                    number.forward_to
                }}</span></span
            >
            <span v-else>Callbacks are not answered</span>
        </p>

        <div class="mt-auto flex items-center gap-2 pt-3">
            <Button
                v-if="number.status === 'active'"
                type="button"
                size="sm"
                @click="openForwarding"
            >
                {{ number.forward_to ? 'Change' : 'Forward callbacks' }}
            </Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                class="ml-auto text-destructive hover:text-destructive"
                :aria-label="`Remove ${number.e164}`"
                @click="openRemove"
            >
                <Trash2 class="size-4" /> Remove
            </Button>
        </div>

        <Dialog v-model:open="forwarding">
            <DialogContent class="sm:max-w-md">
                <div class="pr-8">
                    <DialogTitle>Forward callbacks</DialogTitle>
                    <DialogDescription class="mt-1.5">
                        When someone calls {{ number.e164 }} back, this phone
                        rings.
                    </DialogDescription>
                </div>
                <form class="space-y-4" @submit.prevent="saveForwarding()">
                    <div class="space-y-1.5">
                        <label
                            :for="`forward-${number.id}`"
                            class="text-sm font-medium"
                            >Phone to ring</label
                        >
                        <Input
                            :id="`forward-${number.id}`"
                            v-model="form.forward_to"
                            type="tel"
                            autocomplete="tel"
                            placeholder="+44 7700 900123"
                            required
                            :aria-invalid="!!form.errors.forward_to"
                        />
                        <InputError :message="form.errors.forward_to" />
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <Button
                            v-if="number.forward_to"
                            type="button"
                            variant="ghost"
                            class="mr-auto text-destructive hover:text-destructive"
                            :disabled="form.processing"
                            @click="saveForwarding(true)"
                            >Stop forwarding</Button
                        >
                        <Button
                            v-else
                            type="button"
                            variant="ghost"
                            class="mr-auto"
                            @click="forwarding = false"
                            >Cancel</Button
                        >
                        <Button type="submit" :disabled="form.processing">{{
                            form.processing ? 'Saving…' : 'Save'
                        }}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="confirming">
            <DialogContent class="sm:max-w-md">
                <div class="pr-8">
                    <DialogTitle>Remove {{ number.e164 }}?</DialogTitle>
                    <DialogDescription class="mt-1.5">
                        It stops working for calls, and you may not be able to
                        get it back. Your call history stays.
                    </DialogDescription>
                </div>
                <InputError :message="removeError" />
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        class="mr-auto"
                        :disabled="removing"
                        @click="confirming = false"
                        >Keep number</Button
                    >
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="removing"
                        @click="remove"
                        >{{ removing ? 'Removing…' : 'Remove number' }}</Button
                    >
                </div>
            </DialogContent>
        </Dialog>
    </li>
</template>
