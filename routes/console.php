<?php

use App\V2\Services\CallOrchestrationService;
use App\Jobs\V2\PostOwnerAttentionDigestsJob;
use App\Jobs\V2\ProcessNurtureDueLeadsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('calls:dispatch-due', function (CallOrchestrationService $orchestration) {
    $result = $orchestration->dispatchDue();
    $this->info("Dispatched {$result['messages_sent']} call message(s) and {$result['reminders_sent']} reminder(s).");
})->purpose('Send due call messages and pre-call reminders via Unipile');

Schedule::command('calls:dispatch-due')->everyMinute();
Schedule::command('enrichment:release-stuck')->everyTenMinutes()->withoutOverlapping();

Artisan::command('voice:dispatch-due', function (\App\V2\Voice\VoiceCallScheduler $scheduler) {
    $r = $scheduler->dispatchDue();
    $this->info("AI calling: queued {$r['queued']}, blocked {$r['blocked']}, deferred {$r['deferred']}.");
})->purpose('Queue due AI voice calls for running campaigns (compliance-gated)');

Artisan::command('voice:sync-calls', function (\App\V2\Voice\VoiceCallSync $sync) {
    $this->info("AI calling: applied {$sync->syncPending()} call result(s).");
})->purpose('Fetch results for AI calls that have not reported back');

Schedule::command('voice:sync-calls')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('voice:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('campaigns:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('outreach:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('outreach:enrich-email-waves')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('outreach:enrich-email-waves')
    ->dailyAt('00:20')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('queue:recover --release-stale')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->runInBackground();

// After horizon:terminate / Redis flush: re-push durable work (next_run_at, scheduled posts, workflows).
Schedule::command('queue:refill-from-db')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('queue:monitor-depth')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->runInBackground();

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Schedule::command('model:prune', ['--model' => [\App\Models\AppErrorLog::class]])->daily();

Schedule::command('ai:prompt-regression-weekly --days=7 --limit=50')
    ->weeklyOn(1, '07:30')
    ->withoutOverlapping()
    ->runInBackground();

Artisan::command('nurture:flag-due', function () {
    ProcessNurtureDueLeadsJob::dispatchSync();
    $this->info('Nurture due flags updated.');
})->purpose('Mark nurture leads whose follow-up date has passed');

Schedule::command('nurture:flag-due')->dailyAt('08:00')->withoutOverlapping();

Artisan::command('socifusion:attention-digest {slot=morning}', function (string $slot) {
    if (! in_array($slot, ['morning', 'evening'], true)) {
        $this->error('Slot must be morning or evening.');

        return 1;
    }

    PostOwnerAttentionDigestsJob::dispatchSync($slot);
    $this->info("Attention digests processed ({$slot}).");

    return 0;
})->purpose('Post owner attention digests (morning/evening) when inbox needs you');

$digestMorning = (string) config('socifusion_ai.attention_digest.morning_at', '08:00');
$digestEvening = (string) config('socifusion_ai.attention_digest.evening_at', '18:00');

Schedule::command('socifusion:attention-digest morning')
    ->dailyAt($digestMorning)
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('socifusion:attention-digest evening')
    ->dailyAt($digestEvening)
    ->withoutOverlapping()
    ->runInBackground();

Artisan::command('voice:charge-number-fees', function (\App\V2\Voice\VoiceCredits $credits) {
    $charged = 0;
    \App\Models\VoicePhoneNumber::query()->where('status', 'active')->each(function ($number) use ($credits, &$charged) {
        $charged += $credits->chargeNumberFee($number) > 0 ? 1 : 0;
    });
    $this->info("Charged {$charged} number fee(s).");
})->purpose('Charge the monthly fee for each active AI Calling number');

Schedule::command('voice:charge-number-fees')->dailyAt('03:00')->withoutOverlapping();

Artisan::command('voice:grant-credits {organization} {credits} {--note=Manual grant}', function (\App\V2\Voice\VoiceCredits $credits) {
    $org = (int) $this->argument('organization');
    $credits->grant($org, (float) $this->argument('credits'), (string) $this->option('note'), 'adjustment');
    $this->info('Balance for org '.$org.': '.$credits->balance($org));
})->purpose('Grant AI calling credits to an organization (until self-serve purchase exists)');
