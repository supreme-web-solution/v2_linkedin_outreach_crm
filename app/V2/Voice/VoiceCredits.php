<?php

namespace App\V2\Voice;

use App\Models\VoiceCallSession;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceUsageLedger;

class VoiceCredits
{
    /** Unlimited plan: credits are not required and never block a call. */
    public function unlimited(?int $organizationId = null): bool
    {
        return app(AiCallingSettings::class)->forOrganization($organizationId)['unlimited'];
    }

    /** Monthly rental for one number, charged once per month. Returns credits charged (0 when free, unlimited or already charged). */
    public function chargeNumberFee(VoicePhoneNumber $number): float
    {
        $fee = (float) config('ai_calling.numbers.monthly_fee_credits');
        $org = (int) $number->organization_id;
        // Shared numbers are paid for by the platform; while they are in use, workspaces' own idle numbers cost nothing.
        if ($number->shared || $org === 0 || config('ai_calling.numbers.shared_mode')) {
            return 0.0;
        }
        if ($fee <= 0 || $this->unlimited($org) || ($number->fee_charged_at && $number->fee_charged_at->gt(now()->subMonth()))) {
            return 0.0;
        }

        VoiceUsageLedger::query()->create([
            'organization_id' => $org,
            'type' => 'number_fee',
            'credits' => -$fee,
            'description' => 'Monthly fee for '.$number->e164,
        ]);
        $number->forceFill(['fee_charged_at' => now()])->save();

        return $fee;
    }

    public function balance(int $organizationId): float
    {
        return (float) VoiceUsageLedger::query()->where('organization_id', $organizationId)->sum('credits');
    }

    public function grant(int $organizationId, float $credits, string $description = 'Credit purchase', string $type = 'credit_purchase'): VoiceUsageLedger
    {
        return VoiceUsageLedger::query()->create([
            'organization_id' => $organizationId,
            'type' => $type,
            'credits' => abs($credits),
            'description' => $description,
        ]);
    }

    /**
     * Charge a finished call once (unique on session + type). Returns credits charged.
     */
    public function chargeCall(VoiceCallSession $session, float $providerCostCents, int $durationSeconds): float
    {
        $existing = VoiceUsageLedger::query()->where('call_session_id', $session->id)->where('type', 'call_charge')->first();
        if ($existing) {
            return abs((float) $existing->credits);
        }

        $carrier = $durationSeconds > 0
            ? ceil($durationSeconds / 60) * (float) ($session->carrier_cents_per_minute ?? config('ai_calling.billing.estimated_carrier_cents_per_minute'))
            : 0.0;
        $totalCostCents = $providerCostCents + $carrier;
        $credits = round($totalCostCents * (float) config('ai_calling.billing.markup') / max(0.01, (float) config('ai_calling.billing.credit_value_cents')), 2);

        VoiceUsageLedger::query()->create([
            'organization_id' => $session->organization_id,
            'call_session_id' => $session->id,
            'type' => 'call_charge',
            'credits' => -$credits,
            'cost_cents' => $totalCostCents,
            'description' => 'AI call '.$session->to_number,
        ]);

        $session->forceFill(['credits_charged' => $credits])->save();

        return $credits;
    }

    /** @return array{balance: float, minutes: float, calls: int, unlimited: bool, low: bool} */
    public function summary(int $organizationId): array
    {
        $balance = $this->balance($organizationId);

        return [
            'balance' => round($balance, 2),
            'minutes' => round((float) VoiceCallSession::query()->where('organization_id', $organizationId)->sum('duration_seconds') / 60, 1),
            'calls' => VoiceCallSession::query()->where('organization_id', $organizationId)->whereNotNull('ended_at')->count(),
            'unlimited' => $this->unlimited($organizationId),
            'low' => ! $this->unlimited($organizationId) && $balance < (float) config('ai_calling.billing.low_balance_credits'),
        ];
    }
}
