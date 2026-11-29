<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Play, UserPlus } from '@lucide/vue';

const props = defineProps<{
    campaign: {
        id: number;
        name: string;
        agent: { status?: string } | null;
        phone_number: { status: string } | null;
        contacts_waiting: number;
        contacts_finished: number;
        contacts_excluded: number;
    } | null;
    agents: { id: number; name: string; business_name: string }[];
    numbers: { id: number; e164: string; label: string | null }[];
}>();
const emit = defineEmits<{ addPeople: [] }>();
const open = defineModel<boolean>('open', { required: true });

const agentId = ref<number>();
const numberId = ref<number>();
const busy = ref(false);

// Asked for only when the campaign's own agent or number can no longer be used.
const needsAgent = computed(
    () => props.campaign?.agent?.status !== 'published',
);
const needsNumber = computed(
    () => props.campaign?.phone_number?.status !== 'active',
);
const nobodyLeft = computed(() => !props.campaign?.contacts_waiting);
const blocked = computed(
    () =>
        (needsAgent.value && !agentId.value) ||
        (needsNumber.value && !numberId.value),
);

watch(open, (isOpen) => {
    if (isOpen) {
        agentId.value = props.agents[0]?.id;
        numberId.value = props.numbers[0]?.id;
    }
});

const counts = computed(() => [
    { label: 'Still to call', value: props.campaign?.contacts_waiting ?? 0 },
    { label: 'Finished', value: props.campaign?.contacts_finished ?? 0 },
    { label: 'Excluded', value: props.campaign?.contacts_excluded ?? 0 },
]);

function restart() {
    if (!props.campaign) {
        return;
    }

    router.post(
        `/ai-calling/campaigns/${props.campaign.id}/status`,
        {
            action: 'restart',
            agent_id: needsAgent.value ? agentId.value : null,
            phone_number_id: needsNumber.value ? numberId.value : null,
        },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => {
                busy.value = false;
                open.value = false;
            },
        },
    );
}

function addPeople() {
    open.value = false;
    emit('addPeople');
}

const select = 'h-10 w-full rounded-lg border bg-background px-3 text-sm';
</script>

<template>
    <Dialog :open="open" @update:open="(value) => !busy && (open = value)">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-md">
            <div class="pr-8">
                <DialogTitle>Restart {{ campaign?.name }}</DialogTitle>
                <DialogDescription class="mt-1.5">
                    It carries on from where it stopped.
                </DialogDescription>
            </div>

            <div class="grid grid-cols-3 gap-2 text-center">
                <div
                    v-for="c in counts"
                    :key="c.label"
                    class="rounded-xl bg-muted/60 p-2"
                >
                    <div class="text-lg font-semibold">{{ c.value }}</div>
                    <div class="text-xs text-muted-foreground">
                        {{ c.label }}
                    </div>
                </div>
            </div>

            <p v-if="nobodyLeft" class="text-sm">
                Nobody is left to call. Add more people, then restart.
            </p>
            <ul
                v-else
                class="list-disc space-y-1 pl-5 text-sm text-muted-foreground"
            >
                <li>Finished and excluded people are not called again.</li>
                <li>Tries already used still count.</li>
                <li>Calls go out in the campaign’s calling hours.</li>
            </ul>

            <template v-if="!nobodyLeft">
                <div v-if="needsAgent">
                    <div class="mb-1.5 text-sm font-medium">
                        Choose a new voice agent
                    </div>
                    <AppSelect
                        v-if="agents.length"
                        v-model="agentId"
                        aria-label="Voice agent"
                        :class="select"
                    >
                        <option v-for="a in agents" :key="a.id" :value="a.id">
                            {{ a.name }} · {{ a.business_name }}
                        </option>
                    </AppSelect>
                    <p v-else class="text-sm text-destructive">
                        Publish a voice agent first.
                    </p>
                </div>
                <div v-if="needsNumber">
                    <div class="mb-1.5 text-sm font-medium">Calls from</div>
                    <AppSelect
                        v-if="numbers.length"
                        v-model="numberId"
                        aria-label="Calls from"
                        :class="select"
                    >
                        <option v-for="n in numbers" :key="n.id" :value="n.id">
                            {{ n.e164 }}{{ n.label ? ' · ' + n.label : '' }}
                        </option>
                    </AppSelect>
                    <p v-else class="text-sm text-destructive">
                        Add a phone number first.
                    </p>
                </div>
            </template>

            <div class="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    class="mr-auto"
                    :disabled="busy"
                    @click="open = false"
                    >Cancel</Button
                >
                <Button v-if="nobodyLeft" type="button" @click="addPeople">
                    <UserPlus class="size-4" /> Add people
                </Button>
                <Button
                    v-else
                    type="button"
                    :disabled="blocked || busy"
                    @click="restart"
                >
                    <Play class="size-4" />
                    {{ busy ? 'Restarting…' : 'Restart campaign' }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
