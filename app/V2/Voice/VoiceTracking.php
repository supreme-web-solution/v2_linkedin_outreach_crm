<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\V2UserActivity;
use App\Models\VoiceAppointment;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use App\Models\VoiceProviderEvent;
use Illuminate\Support\Facades\Cache;

/** Read-side helpers: notification bell entries, dashboard KPIs and integration health. */
class VoiceTracking
{
    public function __construct(private readonly VoiceCredits $credits) {}

    /** Add an entry to the owner's notification bell. */
    public function notify(User $owner, int $orgId, string $identifier, array $meta = []): void
    {
        V2UserActivity::query()->create([
            'user_id' => $owner->id,
            'organization_id' => $orgId,
            'module' => 'ai_calling',
            'stat' => 1,
            'identifier' => mb_substr($identifier, 0, 190),
            'meta' => $meta,
        ]);

        // The bell payload is cached for 20s per user; show the new entry immediately.
        Cache::forget("inertia:notifications:{$owner->id}:{$orgId}");
    }

    /** @return array{calls: int, answered: int, qualified: int, appointments: int, opt_outs: int, credits: float, low_credits: bool, in_progress: int, needs_attention: int} */
    public function dashboardSummary(int $orgId, int $days = 7): array
    {
        $since = now()->subDays($days);
        $sessions = VoiceCallSession::query()->where('organization_id', $orgId)->where('created_at', '>=', $since);
        $usage = $this->credits->summary($orgId);

        return [
            'calls' => (clone $sessions)->count(),
            'answered' => (clone $sessions)->where('duration_seconds', '>', 0)->count(),
            'qualified' => (clone $sessions)->whereIn('outcome', ['interested', 'appointment_requested', 'appointment_booked'])->count(),
            'appointments' => VoiceAppointment::query()->where('organization_id', $orgId)->where('status', 'confirmed')->where('created_at', '>=', $since)->count(),
            'opt_outs' => (clone $sessions)->where('outcome', 'opted_out')->count(),
            'credits' => $usage['balance'],
            'low_credits' => $usage['low'],
            'unlimited' => $usage['unlimited'],
            'in_progress' => VoiceCallSession::query()->where('organization_id', $orgId)->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->count(),
            'needs_attention' => $this->needsAttention($orgId),
        ];
    }

    /** Errors and warnings from the last 7 days that a person should look at. */
    public function needsAttention(int $orgId): int
    {
        return VoiceAuditLog::query()
            ->where('organization_id', $orgId)
            ->whereIn('severity', ['error'])
            ->where('created_at', '>=', now()->subDays(7))
            ->count();
    }

    /** When the voice provider last reached us. A long silence during active campaigns means webhooks are broken. */
    public function lastProviderEventAt(): ?string
    {
        return VoiceProviderEvent::query()->latest('id')->value('created_at')?->toIso8601String();
    }
}
