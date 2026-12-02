<?php

namespace App\V2\Ai\Support;

use App\V2\Ai\Services\TurnPlanContext;
use App\V2\Ai\Services\UserTurnIntentService;

/**
 * What the person meant this turn, for tools to act on.
 *
 * The semantic planner reads the whole thread and the workspace and decides the meaning
 * (find vs reach out, stage vs send, new vs saved people, one channel vs many). Tools must act
 * on that decision, not re-guess it from words in the raw message, or two phrasings of the
 * same request end in different actions ("reach out" worked, "start reaching out" did not).
 *
 * The keyword checks in UserTurnIntentService are only used when there is no planner result
 * for this turn (planner off, failed, or the call happens outside a chat turn).
 */
final class TurnMeaning
{
    public function __construct(
        private readonly UserTurnIntentService $keywords,
    ) {}

    /**
     * The planner's result for the current turn, or null when it did not run or fell back to keywords.
     *
     * @return array<string, mixed>|null
     */
    public function plan(): ?array
    {
        $plan = app(TurnPlanContext::class)->get();
        if (! is_array($plan)) {
            return null;
        }

        if (($plan['semantic_source'] ?? '') !== 'llm' || ! empty($plan['planning_degraded'])) {
            return null;
        }

        return $plan;
    }

    public function understood(): bool
    {
        return $this->plan() !== null;
    }

    /** The person wants the people contacted (now, or staged for review) — not only found and saved. */
    public function wantsOutreach(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            return in_array($this->outcome($plan), ['send_now', 'setup_only'], true);
        }

        return $this->keywords->isOutreachCommand($message);
    }

    /** Outreach should be prepared for review, not sent or launched yet. */
    public function setupOnly(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            $semantic = $this->semantic($plan);

            return $this->outcome($plan) === 'setup_only'
                || (! empty($semantic['prepare_only']) && empty($semantic['send_requested']));
        }

        return $this->keywords->wantsCampaignSetupOnly($message);
    }

    /** A written message should be drafted and shown, not sent. */
    public function draftOnly(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            $semantic = $this->semantic($plan);

            return ! empty($semantic['prepare_only']) && empty($semantic['send_requested']);
        }

        return $this->keywords->wantsDraftOnly($message);
    }

    /** Find and save people only; do not draft or start a campaign. */
    public function discoveryOnly(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            return $this->outcome($plan) === 'find_only';
        }

        return $this->keywords->isDiscoveryOnly($message);
    }

    /** A question about what already exists (status, counts, history) — nothing to change. */
    public function informational(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            return $this->outcome($plan) === 'status_only';
        }

        return $this->keywords->isInformational($message);
    }

    /**
     * New people should be found this turn instead of reusing a saved list.
     * The planner decides this from meaning ("find founders in Texas" is new people even without
     * the word "new"); "use the list I already have" keeps saved people.
     */
    public function wantsFreshPeople(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            if (AudienceCommitment::wantsExplicitReuse($plan)) {
                return false;
            }

            $semantic = $this->semantic($plan);

            return AudienceCommitment::requiresDiscoverThisRun($plan)
                || ($semantic['audience_intent'] ?? '') === 'discover';
        }

        return $this->keywords->wantsFreshProspectPull($message);
    }

    /** Search or reach out on more than one channel. */
    public function multichannel(string $message): bool
    {
        $plan = $this->plan();
        if ($plan !== null) {
            $constraints = is_array($plan['constraints'] ?? null) ? $plan['constraints'] : [];
            $semantic = $this->semantic($plan);
            $scope = (string) ($constraints['channel_scope'] ?? $semantic['channel_scope'] ?? '');
            $channels = $constraints['preferred_channels'] ?? $semantic['preferred_channels'] ?? [];

            return $scope === 'multi' || (is_array($channels) && count($channels) >= 2 && $scope !== 'single');
        }

        return $this->keywords->wantsMultichannelDiscovery($message);
    }

    /** How many people the person asked for, when they said. */
    public function requestedCount(): ?int
    {
        $plan = $this->plan();
        if ($plan === null) {
            return null;
        }

        $count = AudienceCommitment::requestedCount($plan);

        return $count > 0 ? $count : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function outcome(array $plan): string
    {
        return (string) ($plan['required_outcome'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function semantic(array $plan): array
    {
        return is_array($plan['semantic'] ?? null) ? $plan['semantic'] : [];
    }
}
