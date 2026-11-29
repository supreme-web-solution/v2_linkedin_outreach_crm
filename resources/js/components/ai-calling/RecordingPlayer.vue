<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Download, LoaderCircle, Pause, Play } from '@lucide/vue';

const props = defineProps<{
    src: string;
    /** Length of the call, shown until the audio says its own. */
    seconds?: number | null;
}>();

const audio = ref<HTMLAudioElement | null>(null);
const playing = ref(false);
const waiting = ref(false);
const failed = ref(false);
const time = ref(0);
const length = ref(props.seconds ?? 0);
const speeds = [1, 1.5, 2];
const speed = ref(1);

const clock = (value: number) => {
    const s = Math.floor(value);

    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};
const progress = computed(() =>
    length.value ? Math.min(100, (time.value / length.value) * 100) : 0,
);

function measure() {
    const d = audio.value?.duration;

    if (d && Number.isFinite(d)) {
        length.value = d;
    }
}

function toggle() {
    const el = audio.value;

    if (!el) {
        return;
    }

    if (!el.paused) {
        el.pause();

        return;
    }

    waiting.value = true;
    // A failure to load is reported by the error event.
    el.play().catch(() => (waiting.value = false));
}

function seek(e: Event) {
    const to = Number((e.target as HTMLInputElement).value);
    time.value = to;

    if (audio.value) {
        audio.value.currentTime = to;
    }
}

function changeSpeed() {
    speed.value = speeds[(speeds.indexOf(speed.value) + 1) % speeds.length];

    if (audio.value) {
        audio.value.playbackRate = speed.value;
    }
}

function retry() {
    failed.value = false;
    waiting.value = false;
    audio.value?.load();
    toggle();
}

function onError() {
    failed.value = true;
    playing.value = false;
    waiting.value = false;
}

// Closing the call must not leave it talking.
onBeforeUnmount(() => audio.value?.pause());
</script>

<template>
    <div class="rounded-xl border bg-background p-3">
        <audio
            ref="audio"
            :src="src"
            preload="none"
            @loadedmetadata="measure"
            @durationchange="measure"
            @timeupdate="time = audio?.currentTime ?? 0"
            @play="playing = true"
            @playing="waiting = false"
            @waiting="waiting = true"
            @canplay="waiting = false"
            @pause="
                playing = false;
                waiting = false;
            "
            @error="onError"
        />

        <p v-if="failed" role="alert" class="text-sm text-destructive">
            We could not play this recording.
            <Button type="button" variant="link" class="px-1" @click="retry"
                >Try again</Button
            >
        </p>

        <div v-else class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <Button
                type="button"
                size="icon"
                class="size-10 shrink-0 rounded-full"
                :aria-label="playing ? 'Pause' : 'Play recording'"
                @click="toggle"
            >
                <LoaderCircle v-if="waiting" class="size-5 animate-spin" />
                <Pause v-else-if="playing" class="size-5" />
                <Play v-else class="size-5" />
            </Button>

            <input
                type="range"
                min="0"
                step="1"
                :max="Math.ceil(length)"
                :value="time"
                :aria-valuetext="`${clock(time)} of ${clock(length)}`"
                aria-label="Position in the recording"
                class="h-1.5 min-w-24 flex-1 cursor-pointer appearance-none rounded-full accent-primary"
                :style="{
                    background: `linear-gradient(to right, var(--primary) ${progress}%, var(--muted) ${progress}%)`,
                }"
                @input="seek"
            />

            <div class="ml-auto flex items-center gap-1">
                <span
                    class="mr-1 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                    >{{ clock(time) }} / {{ clock(length) }}</span
                >
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="w-12 tabular-nums"
                    :aria-label="`Playback speed ${speed} times. Change speed`"
                    @click="changeSpeed"
                    >{{ speed }}×</Button
                >
                <Button as-child variant="ghost" size="icon" class="size-8">
                    <a
                        :href="`${src}?download=1`"
                        download
                        aria-label="Download the recording"
                        title="Download"
                        ><Download class="size-4"
                    /></a>
                </Button>
            </div>
        </div>
    </div>
</template>
