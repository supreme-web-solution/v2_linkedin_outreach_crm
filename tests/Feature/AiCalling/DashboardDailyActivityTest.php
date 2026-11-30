<?php

namespace Tests\Feature\AiCalling;

use App\Models\V2Organization;
use App\Models\VoiceCallSession;
use App\V2\Voice\VoiceTracking;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardDailyActivityTest extends TestCase
{
    use RefreshDatabase;

    private function newCall(int $orgId, CarbonInterface $at, int $duration): void
    {
        $session = VoiceCallSession::query()->create([
            'organization_id' => $orgId, 'idempotency_key' => uniqid('d'), 'status' => 'completed',
            'to_number' => '+447911000001', 'from_number' => '+441234567890', 'duration_seconds' => $duration,
        ]);
        $session->forceFill(['created_at' => $at])->save();
    }

    public function test_every_day_of_the_period_is_listed_and_matches_the_totals(): void
    {
        Carbon::setTestNow('2026-11-30 15:00:00');
        $org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'org-daily', 'status' => 'active']);
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'org-other', 'status' => 'active']);

        $this->newCall($org->id, now(), 42);
        $this->newCall($org->id, now(), 0);
        $this->newCall($org->id, now()->subDays(6)->startOfDay(), 10);
        $this->newCall($org->id, now()->subDays(7), 10); // before the period
        $this->newCall($other->id, now(), 10);

        $tracking = app(VoiceTracking::class);
        $daily = $tracking->dailyActivity($org->id);
        $summary = $tracking->dashboardSummary($org->id);

        $this->assertCount(7, $daily);
        $this->assertSame(['date' => '2026-11-24', 'calls' => 1, 'answered' => 1], $daily[0]);
        $this->assertSame(['date' => '2026-11-27', 'calls' => 0, 'answered' => 0], $daily[3]);
        $this->assertSame(['date' => '2026-11-30', 'calls' => 2, 'answered' => 1], $daily[6]);
        $this->assertSame(array_sum(array_column($daily, 'calls')), $summary['calls']);
        $this->assertSame(array_sum(array_column($daily, 'answered')), $summary['answered']);
    }
}
