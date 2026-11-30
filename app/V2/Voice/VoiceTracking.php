<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\V2UserActivity;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\Models\VoiceProviderEvent;
use Carbon\CarbonInterface;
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

    /** @return array{calls: int, answered: int, qualified: int, appointments: int, opt_outs: int, credits: float, low_credits: bool, in_progress: int} */
    public function dashboardSummary(int $orgId, int $days = 7): array
    {
        $since = $this->periodStart($days);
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
        ];
    }

    /**
     * Calls per calendar day over the same period as dashboardSummary(), oldest first.
     * Days with no calls are included, so a chart has no gaps.
     *
     * @return list<array{date: string, calls: int, answered: int}>
     */
    public function dailyActivity(int $orgId, int $days = 7): array
    {
        $since = $this->periodStart($days);
        $rows = VoiceCallSession::query()
            ->where('organization_id', $orgId)
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as calls, SUM(CASE WHEN duration_seconds > 0 THEN 1 ELSE 0 END) as answered')
            ->groupByRaw('DATE(created_at)')
            ->toBase()
            ->get()
            ->keyBy('day');

        return array_map(function (int $offset) use ($since, $rows) {
            $date = $since->copy()->addDays($offset)->toDateString();

            return [
                'date' => $date,
                'calls' => (int) ($rows[$date]->calls ?? 0),
                'answered' => (int) ($rows[$date]->answered ?? 0),
            ];
        }, range(0, max(1, $days) - 1));
    }

    /** The last N calendar days, today included. */
    private function periodStart(int $days): CarbonInterface
    {
        return now()->subDays(max(1, $days) - 1)->startOfDay();
    }

    /** When the voice provider last reached us. A long silence during active campaigns means webhooks are broken. */
    public function lastProviderEventAt(): ?string
    {
        return VoiceProviderEvent::query()->latest('id')->value('created_at')?->toIso8601String();
    }
}
