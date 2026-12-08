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

Artisan::command('voice:auto-call-leads', function (\App\V2\Voice\VoiceAutoCaller $caller) {
    \App\Models\AiEmployeeSetting::query()->where('auto_call', true)->with('user')->each(function ($setting) use ($caller) {
        try {
            $queued = $caller->run($setting);
            if ($queued > 0) {
                $this->info("Organisation {$setting->organization_id}: {$queued} leads queued.");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    });
})->purpose('Queue new leads for accounts that let the AI call on its own');

Schedule::command('voice:auto-call-leads')->hourly()->withoutOverlapping();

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

Artisan::command('whitelabel:refresh-domains', function (\App\V2\WhiteLabel\DomainService $domains) {
    if (! $domains->available()) {
        return;
    }

    // Confirmed domains whose certificate is not ready yet. Oldest check first.
    \App\Models\WhiteLabel::query()
        ->whereNotNull('verified_domain')
        ->where(fn ($query) => $query
            ->whereNull('cloudflare_status')->orWhere('cloudflare_status', '!=', 'active')
            ->orWhereNull('cloudflare_ssl_status')->orWhere('cloudflare_ssl_status', '!=', 'active'))
        ->orderBy('domain_checked_at')
        ->limit(50)
        ->get()
        ->each(fn ($brand) => $domains->check($brand));
})->purpose('Refresh white-label domains that are still getting their certificate');

Schedule::command('whitelabel:refresh-domains')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('whitelabel:local-domain {email} {host=brand.localhost}', function () {
    if (! app()->isLocal()) {
        $this->error('For local development only.');

        return 1;
    }

    $user = \App\Models\User::query()->where('email', $this->argument('email'))->firstOrFail();
    $host = strtolower((string) $this->argument('host'));
    abort_unless(str_ends_with($host, '.localhost'), 422, 'Use a name ending in .localhost');

    $brand = \App\Models\WhiteLabel::query()->firstOrNew(['owner_user_id' => $user->id]);
    $brand->brand_name ??= 'Acme';
    $brand->forceFill(['domain' => $host, 'verified_domain' => $host, 'domain_verified_at' => now()])->save();

    $this->info('Open '.$brand->url('login'));
})->purpose('Point a *.localhost name at an account\'s brand, without DNS');

Artisan::command('whitelabel:release {domain}', function (\App\V2\WhiteLabel\DomainService $domains) {
    $brand = \App\Models\WhiteLabel::query()->where('verified_domain', strtolower((string) $this->argument('domain')))->firstOrFail();
    $domains->remove($brand);
    $this->info('Released.');
})->purpose('Disconnect a domain from the account that holds it (support use)');

// One-off switch to a new set of JVZoo products. Safe to repeat: purchases of current products are kept.
Artisan::command('billing:reset-to-fe {--force : Apply the changes. Without it, only report them}', function (\App\V2\Services\EntitlementService $entitlements) {
    $apply = (bool) $this->option('force');
    if ($apply) {
        $this->call('db:seed', ['--class' => \Database\Seeders\ProductSeeder::class, '--force' => true]);
    }

    // What current products grant, read from config so a dry run needs no database changes.
    $current = collect(config('billing.jvzoo_products', []))->mapWithKeys(fn (array $product) => [
        (string) $product['product_id'] => isset($product['bundle'])
            ? config('billing.bundles.'.$product['bundle'], [])
            : ($product['entitlements'] ?? []),
    ]);

    $changed = 0;
    $skipped = 0;
    \App\Models\User::query()->chunkById(200, function ($users) use ($entitlements, $current, $apply, &$changed, &$skipped) {
        foreach ($users as $user) {
            if ($entitlements->isPlatformAdmin($user)) {
                $skipped++;

                continue;
            }

            $before = $entitlements->list($user);
            $sales = \App\Models\V2ProductTransaction::query()->where('user_id', $user->id)->get();
            $refunded = $sales->where('transaction_type', 'RFND')->pluck('transaction_id');
            $bought = $sales->where('transaction_type', 'SALE')
                ->whereNotIn('transaction_id', $refunded)
                ->flatMap(fn ($sale) => $current->get($sale->product_id, []));

            // Switches only an admin sets are not products, so they stay.
            $after = collect(['FE'])
                ->merge(array_intersect($before, ['WhiteLabel', 'AiCalling']))
                ->merge($bought)
                ->unique()->values()->all();

            if (array_diff($before, $after) === [] && array_diff($after, $before) === []) {
                continue;
            }

            $changed++;
            $this->line($user->email.': ['.implode(', ', $before).'] -> ['.implode(', ', $after).']');
            if ($apply) {
                $user->forceFill(['entitlements' => $after])->save();
            }
        }
    });

    $this->info(($apply ? 'Changed ' : 'Would change ').$changed.' account(s); '.$skipped.' platform admin(s) left as they are.');
    if (! $apply) {
        $this->comment('Nothing was changed. Run again with --force to apply.');
    }
})->purpose('Remove old product IDs and put accounts back to FE plus what they bought from current products');

