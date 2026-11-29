<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, useId, watch } from 'vue';
import AppSelect from '@/components/ui/AppSelect.vue';
import { Button } from '@/components/ui/button';
import { withIntroduction } from '@/lib/voiceAgentForm';
import type {
    AgentSettings,
    VoiceChoice,
    VoiceTemplate,
} from '@/lib/voiceAgentForm';
import {
    voiceAvatar as avatar,
    voicePersona as persona,
} from '@/lib/voiceAgents';
import {
    BookOpen,
    Check,
    ChevronDown,
    MessageSquareText,
    Play,
    Plus,
    SlidersHorizontal,
    Square,
    X,
} from '@lucide/vue';

const props = defineProps<{
    templates: Record<string, VoiceTemplate>;
    voices: VoiceChoice[];
    defaultVoiceSample: string | null;
    /** Tighter, single-column layout for the edit window. */
    compact?: boolean;
}>();

const form = defineModel<InertiaForm<AgentSettings>>('form', {
    required: true,
});
const pickerId = useId();

const roleName = (key: string) =>
    (props.templates[key]?.label ?? '').replace(/^AI /, '');

const tones = [
    { value: 'professional', label: 'Professional' },
    { value: 'friendly', label: 'Friendly' },
    { value: 'consultative', label: 'Consultative' },
    { value: 'energetic', label: 'Energetic' },
];
const speeds = [
    { value: 'slow', label: 'Slow' },
    { value: 'normal', label: 'Normal' },
    { value: 'fast', label: 'Fast' },
];

const open = reactive({ script: false, knowledge: false, more: false });

const tpl = computed(() => props.templates[form.value.template]);
const knowledgeFields: [string, string, string][] = [
    ['company', 'About your business', 'What you do and who you help'],
    ['services', 'Products and services', 'What you offer'],
    ['pricing', 'Pricing', 'Only prices written here are quoted'],
    ['faqs', 'Common questions', 'Questions and your answers'],
    [
        'objections',
        'Common objections',
        'e.g. "We already have an agency" and your reply',
    ],
    ['booking', 'Next step', 'e.g. "Book a 20 minute call"'],
];
const knowledgeCount = computed(
    () =>
        knowledgeFields.filter(([key]) => form.value.knowledge[key]?.trim())
            .length + (form.value.restrictions.trim() ? 1 : 0),
);
const openingHint = 'Type {{contact_name}} where their name should be said.';

/** What the contact hears first, mirroring the AI introduction the server adds. */
const preview = computed(() => {
    const own = form.value.opening_line.trim();

    return (
        own
            ? withIntroduction(own, form.value.business_name)
            : tpl.value.opening_line
    )
        .replaceAll('{{contact_name}}', 'Jordan')
        .replaceAll('{{agent_name}}', form.value.name.trim() || 'your agent')
        .replaceAll(
            '{{business_name}}',
            form.value.business_name.trim() || 'your business',
        );
});

const voiceLabel = (v: VoiceChoice) =>
    [v.name, [v.gender, v.accent].filter(Boolean).join(', ')]
        .filter(Boolean)
        .join(' · ');
/** A saved voice that is no longer offered must still show as the current choice. */
const unlistedVoice = computed(
    () =>
        form.value.voice_id !== '' &&
        !props.voices.some((v) => v.id === form.value.voice_id),
);
const sample = computed(() =>
    form.value.voice_id
        ? (props.voices.find((v) => v.id === form.value.voice_id)?.preview ??
          null)
        : props.defaultVoiceSample,
);

const playing = ref(false);
let audio: HTMLAudioElement | null = null;

function stopVoice() {
    audio?.pause();
    audio = null;
    playing.value = false;
}

function toggleVoice() {
    if (playing.value) {
        stopVoice();

        return;
    }

    if (!sample.value) {
        return;
    }

    audio = new Audio(sample.value);
    audio.onended = stopVoice;
    audio.onerror = stopVoice;
    playing.value = true;
    audio.play().catch(stopVoice);
}

watch(() => form.value.voice_id, stopVoice);
watch(
    () => form.value.processing,
    (busy) => busy && stopVoice(),
);
onBeforeUnmount(stopVoice);

function pickTemplate(key: string) {
    if (form.value.template === key) {
        return;
    }

    // Swap in the new standard questions only if the old ones were not edited.
    const untouched =
        JSON.stringify(form.value.qualification_questions) ===
        JSON.stringify(tpl.value.questions);

    form.value.template = key;

    if (untouched) {
        form.value.qualification_questions = [
            ...props.templates[key].questions,
        ];
    }
}

// Open the folded section that holds a field with a problem.
watch(
    () => Object.keys(form.value.errors),
    (keys) => {
        open.more = open.more || keys.includes('transfer_number');
        open.script =
            open.script ||
            keys.some((k) => ['opening_line', 'objective'].includes(k));
        open.knowledge =
            open.knowledge ||
            keys.some((k) => k.startsWith('knowledge') || k === 'restrictions');
    },
);

const field =
    'w-full rounded-lg border bg-background px-3 text-sm outline-none transition focus:border-primary focus:ring-2 focus:ring-primary/20';
const chip = (active: boolean) => [
    'rounded-full border px-3.5 py-1.5 text-sm font-medium transition',
    active
        ? 'border-primary bg-primary text-primary-foreground shadow-sm'
        : 'bg-background text-foreground/70 hover:border-primary/40 hover:text-foreground',
];
</script>

<template>
    <div class="space-y-6">
        <section>
            <h2 :id="pickerId" class="mb-3 text-lg font-semibold">
                Who should make your calls?
            </h2>
            <div
                role="radiogroup"
                :aria-labelledby="pickerId"
                :class="
                    compact
                        ? 'grid gap-3 sm:grid-cols-3'
                        : 'grid gap-4 md:grid-cols-3'
                "
            >
                <button
                    v-for="(t, key) in templates"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="form.template === key"
                    class="group relative flex items-center gap-4 overflow-hidden rounded-2xl border bg-card p-4 text-left shadow-sm transition duration-200 hover:-translate-y-0.5 hover:shadow-lg focus-visible:ring-2 focus-visible:ring-primary"
                    :class="[
                        form.template === key
                            ? 'border-primary shadow-lg ring-2 ring-primary/30'
                            : 'hover:border-primary/40',
                        compact
                            ? 'sm:gap-3 sm:p-3'
                            : 'md:flex-col md:gap-0 md:p-5 md:text-center',
                    ]"
                    @click="pickTemplate(String(key))"
                >
                    <span
                        class="pointer-events-none absolute inset-0 bg-gradient-to-b to-transparent transition-opacity"
                        :class="[
                            compact ? '' : 'md:bottom-auto md:h-32',
                            persona(String(key)).glow,
                            form.template === key
                                ? 'opacity-100'
                                : 'opacity-50 group-hover:opacity-80',
                        ]"
                    />
                    <span
                        v-if="form.template === key"
                        class="absolute top-3 right-3 flex size-6 items-center justify-center rounded-full bg-primary text-primary-foreground shadow"
                    >
                        <Check class="size-4" />
                    </span>
                    <span
                        class="relative shrink-0"
                        :class="{ 'md:mb-3': !compact }"
                    >
                        <span
                            v-if="form.template === key"
                            class="absolute inset-0 rounded-full bg-primary/30 motion-safe:animate-ping"
                            style="animation-duration: 2.4s"
                        />
                        <img
                            :src="avatar(String(key))"
                            alt=""
                            class="relative rounded-full object-cover shadow-md ring-4 ring-card transition duration-300 group-hover:scale-105"
                            :class="compact ? 'size-14' : 'size-20 md:size-28'"
                        />
                        <span
                            v-if="!compact"
                            class="absolute right-1 bottom-1 size-3.5 rounded-full bg-emerald-500 ring-2 ring-card md:right-2 md:bottom-2"
                        />
                    </span>
                    <span
                        class="relative flex min-w-0 flex-col items-start gap-1"
                        :class="{ 'md:items-center': !compact }"
                    >
                        <span
                            class="font-semibold"
                            :class="compact ? 'text-sm' : 'text-base'"
                            >{{ roleName(String(key)) }}</span
                        >
                        <span
                            v-if="!compact"
                            class="text-sm text-muted-foreground"
                            >{{ persona(String(key)).tagline }}</span
                        >
                        <span
                            v-if="!compact"
                            class="mt-1 rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium"
                            >Best for: {{ persona(String(key)).best }}</span
                        >
                    </span>
                </button>
            </div>
        </section>

        <div class="grid gap-4" :class="{ 'lg:grid-cols-5': !compact }">
            <section
                class="space-y-4 rounded-2xl border bg-card p-5 shadow-sm"
                :class="{ 'lg:col-span-3': !compact }"
            >
                <h2 class="text-lg font-semibold">Make it yours</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-sm font-medium">
                        Agent name
                        <input
                            v-model="form.name"
                            placeholder="e.g. Sarah"
                            :class="field"
                            class="mt-1.5 h-10 font-normal"
                            required
                        />
                    </label>
                    <label class="block text-sm font-medium">
                        Business name
                        <input
                            v-model="form.business_name"
                            placeholder="e.g. Acme Studio"
                            :class="field"
                            class="mt-1.5 h-10 font-normal"
                            required
                        />
                    </label>
                </div>
                <div>
                    <div class="mb-1.5 text-sm font-medium">Voice</div>
                    <div class="flex gap-2">
                        <AppSelect
                            v-model="form.voice_id"
                            aria-label="Voice"
                            class="h-10 min-w-0 flex-1 rounded-lg border bg-background px-3 text-sm"
                        >
                            <option value="">Default voice</option>
                            <option v-if="unlistedVoice" :value="form.voice_id">
                                Current voice
                            </option>
                            <option
                                v-for="v in voices"
                                :key="v.id"
                                :value="v.id"
                            >
                                {{ voiceLabel(v) }}
                            </option>
                        </AppSelect>
                        <Button
                            type="button"
                            class="h-10"
                            :disabled="!sample"
                            :title="
                                sample ? undefined : 'No sample for this voice'
                            "
                            @click="toggleVoice"
                        >
                            <component
                                :is="playing ? Square : Play"
                                class="size-4"
                            />
                            {{ playing ? 'Stop' : 'Listen' }}
                        </Button>
                    </div>
                </div>
                <div>
                    <div class="mb-1.5 text-sm font-medium">Tone</div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="t in tones"
                            :key="t.value"
                            type="button"
                            :aria-pressed="form.personality === t.value"
                            :class="chip(form.personality === t.value)"
                            @click="form.personality = t.value"
                        >
                            {{ t.label }}
                        </button>
                    </div>
                </div>
            </section>

            <aside
                class="relative flex flex-col overflow-hidden rounded-2xl bg-gradient-to-br from-slate-900 via-slate-900 to-blue-950 p-5 text-white shadow-lg"
                :class="{ 'lg:col-span-2': !compact }"
            >
                <div
                    class="pointer-events-none absolute -top-16 -right-16 size-48 rounded-full bg-blue-500/25 blur-3xl"
                />
                <div class="relative flex items-center gap-3">
                    <img
                        :src="avatar(form.template)"
                        alt=""
                        class="size-14 rounded-full object-cover ring-2 ring-white/30"
                    />
                    <div class="min-w-0">
                        <div class="truncate font-semibold">
                            {{ form.name.trim() || 'Your agent' }}
                        </div>
                        <div class="truncate text-xs text-white/60">
                            {{ roleName(form.template) }}
                        </div>
                    </div>
                    <div
                        class="voice-bars ml-auto"
                        :class="{ 'is-playing': playing }"
                        aria-hidden="true"
                    >
                        <span v-for="i in 5" :key="i" />
                    </div>
                </div>
                <div
                    class="relative mt-5 text-xs font-medium tracking-wide text-white/50 uppercase"
                >
                    First thing they hear
                </div>
                <p
                    class="relative mt-2 rounded-2xl rounded-tl-sm bg-white/10 p-4 text-sm leading-relaxed ring-1 ring-white/10"
                    aria-live="polite"
                >
                    {{ preview }}
                </p>
            </aside>
        </div>

        <div
            class="divide-y overflow-hidden rounded-2xl border bg-card shadow-sm"
        >
            <div>
                <button
                    type="button"
                    class="flex w-full items-center gap-3 p-4 text-left hover:bg-muted/50"
                    :aria-expanded="open.script"
                    @click="open.script = !open.script"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                        ><MessageSquareText class="size-4"
                    /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold">Script</span>
                        <span class="block text-xs text-muted-foreground"
                            >Ready to use ·
                            {{
                                form.qualification_questions.filter(Boolean)
                                    .length
                            }}
                            questions</span
                        >
                    </span>
                    <ChevronDown
                        class="size-4 shrink-0 transition-transform"
                        :class="{ 'rotate-180': open.script }"
                    />
                </button>
                <div v-show="open.script" class="space-y-4 px-4 pb-4">
                    <label class="block text-sm font-medium">
                        Opening line
                        <textarea
                            v-model="form.opening_line"
                            rows="2"
                            :class="field"
                            class="mt-1.5 py-2 font-normal"
                            placeholder="Leave empty to use the one shown in the preview"
                        />
                        <span
                            class="mt-1 block text-xs font-normal text-muted-foreground"
                            v-text="openingHint"
                        />
                    </label>
                    <label class="block text-sm font-medium">
                        Goal of the call
                        <textarea
                            v-model="form.objective"
                            rows="2"
                            :class="field"
                            class="mt-1.5 py-2 font-normal"
                            :placeholder="tpl.objective"
                        />
                    </label>
                    <div>
                        <div class="mb-1.5 text-sm font-medium">
                            Questions it asks
                        </div>
                        <div class="space-y-2">
                            <div
                                v-for="(_, i) in form.qualification_questions"
                                :key="i"
                                class="flex gap-2"
                            >
                                <input
                                    v-model="form.qualification_questions[i]"
                                    :aria-label="`Question ${i + 1}`"
                                    :class="field"
                                    class="h-10"
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-10 shrink-0"
                                    :aria-label="`Remove question ${i + 1}`"
                                    @click="
                                        form.qualification_questions.splice(
                                            i,
                                            1,
                                        )
                                    "
                                >
                                    <X class="size-4" />
                                </Button>
                            </div>
                            <button
                                v-if="form.qualification_questions.length < 10"
                                type="button"
                                class="flex items-center gap-1 text-sm font-medium text-primary"
                                @click="form.qualification_questions.push('')"
                            >
                                <Plus class="size-4" /> Add question
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div>
                <button
                    type="button"
                    class="flex w-full items-center gap-3 p-4 text-left hover:bg-muted/50"
                    :aria-expanded="open.knowledge"
                    @click="open.knowledge = !open.knowledge"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                        ><BookOpen class="size-4"
                    /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold"
                            >Business knowledge</span
                        >
                        <span class="block text-xs text-muted-foreground">{{
                            knowledgeCount
                                ? `${knowledgeCount} added`
                                : 'Recommended · it only states facts you add'
                        }}</span>
                    </span>
                    <ChevronDown
                        class="size-4 shrink-0 transition-transform"
                        :class="{ 'rotate-180': open.knowledge }"
                    />
                </button>
                <div
                    v-show="open.knowledge"
                    class="grid gap-3 px-4 pb-4 md:grid-cols-2"
                >
                    <label
                        v-for="[key, label, hint] in knowledgeFields"
                        :key="key"
                        class="block text-sm font-medium"
                    >
                        {{ label }}
                        <textarea
                            v-model="form.knowledge[key]"
                            rows="3"
                            :placeholder="hint"
                            :class="field"
                            class="mt-1.5 py-2 font-normal"
                        />
                    </label>
                    <label class="block text-sm font-medium md:col-span-2">
                        Never say or promise
                        <textarea
                            v-model="form.restrictions"
                            rows="2"
                            placeholder="e.g. Never guarantee results"
                            :class="field"
                            class="mt-1.5 py-2 font-normal"
                        />
                    </label>
                </div>
            </div>

            <div>
                <button
                    type="button"
                    class="flex w-full items-center gap-3 p-4 text-left hover:bg-muted/50"
                    :aria-expanded="open.more"
                    @click="open.more = !open.more"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                        ><SlidersHorizontal class="size-4"
                    /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold"
                            >More options</span
                        >
                        <span class="block text-xs text-muted-foreground"
                            >Speaking speed and transfer to a person</span
                        >
                    </span>
                    <ChevronDown
                        class="size-4 shrink-0 transition-transform"
                        :class="{ 'rotate-180': open.more }"
                    />
                </button>
                <div
                    v-show="open.more"
                    class="grid gap-4 px-4 pb-4 md:grid-cols-2"
                >
                    <div>
                        <div class="mb-1.5 text-sm font-medium">
                            Speaking speed
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="s in speeds"
                                :key="s.value"
                                type="button"
                                :aria-pressed="form.speaking_speed === s.value"
                                :class="chip(form.speaking_speed === s.value)"
                                @click="form.speaking_speed = s.value"
                            >
                                {{ s.label }}
                            </button>
                        </div>
                    </div>
                    <label class="block text-sm font-medium">
                        Transfer calls to (optional)
                        <input
                            v-model="form.transfer_number"
                            placeholder="+441234567890"
                            :class="field"
                            class="mt-1.5 h-10 font-normal"
                        />
                    </label>
                </div>
            </div>
        </div>

        <div
            v-if="Object.keys(form.errors).length"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ Object.values(form.errors)[0] }}
        </div>
    </div>
</template>
<style scoped>
.voice-bars {
    display: flex;
    height: 1.5rem;
    align-items: center;
    gap: 3px;
}

.voice-bars span {
    width: 3px;
    height: 100%;
    border-radius: 9999px;
    background: rgb(96 165 250);
    transform: scaleY(0.35);
    animation: voice-idle 1.8s ease-in-out infinite;
}

.voice-bars.is-playing span {
    animation: voice-talk 0.7s ease-in-out infinite;
}

.voice-bars span:nth-child(2) {
    animation-delay: -0.3s;
}

.voice-bars span:nth-child(3) {
    animation-delay: -0.6s;
}

.voice-bars span:nth-child(4) {
    animation-delay: -0.15s;
}

.voice-bars span:nth-child(5) {
    animation-delay: -0.45s;
}

@keyframes voice-idle {
    50% {
        transform: scaleY(0.6);
    }
}

@keyframes voice-talk {
    50% {
        transform: scaleY(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .voice-bars span {
        animation: none !important;
    }
}
</style>
