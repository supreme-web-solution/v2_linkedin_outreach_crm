/** The look of each ready-made voice agent, shared by the AI Calling pages. */
export interface VoicePersona {
    tagline: string;
    best: string;
    glow: string;
}

export const voicePersonas: Record<string, VoicePersona> = {
    lead_qualifier: {
        tagline: 'Finds who is worth your time',
        best: 'New leads',
        glow: 'from-blue-500/30 via-sky-400/15',
    },
    appointment_setter: {
        tagline: 'Books meetings with your team',
        best: 'Interested prospects',
        glow: 'from-violet-500/30 via-fuchsia-400/15',
    },
    follow_up: {
        tagline: 'Calls back people who showed interest',
        best: 'Warm contacts',
        glow: 'from-emerald-500/30 via-teal-400/15',
    },
};

export const voicePersona = (key?: string | null): VoicePersona =>
    voicePersonas[key ?? ''] ?? voicePersonas.lead_qualifier;

export const voiceAvatar = (key?: string | null): string =>
    `/images/voice-agents/${key && voicePersonas[key] ? key : 'lead_qualifier'}.webp`;
