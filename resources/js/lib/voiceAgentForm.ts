/** The settings of a voice agent, shared by the "new agent" form and the edit window. */

export interface VoiceTemplate {
    label: string;
    description: string;
    objective: string;
    opening_line: string;
    questions: string[];
}

export interface VoiceChoice {
    id: string;
    name: string;
    provider: string;
    gender: string;
    accent: string | null;
    preview?: string | null;
}

export type AgentSettings = {
    template: string;
    name: string;
    business_name: string;
    voice_id: string;
    language: string;
    personality: string;
    speaking_speed: string;
    objective: string;
    opening_line: string;
    knowledge: Record<string, string>;
    qualification_questions: string[];
    restrictions: string;
    transfer_number: string;
};

/** A saved agent as the server sends it. */
export type SavedAgentSettings = {
    [K in keyof AgentSettings]?: K extends 'knowledge'
        ? Record<string, string | null> | null
        : AgentSettings[K] | null;
};

const knowledgeKeys = [
    'company',
    'services',
    'pricing',
    'target_customers',
    'hours',
    'booking',
    'faqs',
    'objections',
];

/** The server puts this in front of any opening line that does not say it is an AI. */
export function withDisclosure(line: string): string {
    const text = line.trim();

    return text &&
        /\b(AI|A\.I\.|artificial|automated|virtual assistant|digital assistant)\b/i.test(
            text,
        )
        ? text
        : `This is {{agent_name}}, an AI assistant calling for {{business_name}}. ${text}`;
}

export function agentSettings(
    templates: Record<string, VoiceTemplate>,
    saved: SavedAgentSettings = {},
): AgentSettings {
    const template = saved.template ?? 'lead_qualifier';
    const standard = templates[template];
    const opening = saved.opening_line ?? '';
    const objective = saved.objective ?? '';

    return {
        template,
        name: saved.name ?? '',
        business_name: saved.business_name ?? '',
        voice_id: saved.voice_id ?? '',
        language: saved.language ?? 'en-US',
        personality: saved.personality ?? 'professional',
        speaking_speed: saved.speaking_speed ?? 'normal',
        // Standard wording is left blank, so it follows the caller type if that changes.
        objective: objective === standard?.objective ? '' : objective,
        opening_line:
            standard &&
            [
                standard.opening_line,
                withDisclosure(standard.opening_line),
            ].includes(opening)
                ? ''
                : opening,
        knowledge: Object.fromEntries(
            [
                ...new Set([
                    ...knowledgeKeys,
                    ...Object.keys(saved.knowledge ?? {}),
                ]),
            ].map((key) => [key, saved.knowledge?.[key] ?? '']),
        ),
        qualification_questions: [
            ...(saved.qualification_questions ?? standard?.questions ?? []),
        ],
        restrictions: saved.restrictions ?? '',
        transfer_number: saved.transfer_number ?? '',
    };
}
