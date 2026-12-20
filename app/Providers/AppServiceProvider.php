<?php

namespace App\Providers;

use App\V2\Services\AppErrorRecorder;
use App\V2\Services\ProviderHealth;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // AI Calling: swap the adapter here to move to another voice provider.
        $this->app->bind(
            \App\V2\Voice\VoiceProviderInterface::class,
            \App\V2\Voice\Providers\RetellVoiceProvider::class,
        );

        // One brand per request or job.
        $this->app->scoped(\App\V2\WhiteLabel\BrandContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->applyAiCallingSettings();
        $this->configureApiRateLimits();
        $this->configureHorizonDevCommands();
        $this->configureHorizonForWindows();
        $this->configureHorizonSlackAlerts();
        $this->configureSeoDefaults();
        $this->configureAiFailoverLogging();
        $this->recordErrorsForAdmins();
        $this->configureWhiteLabel();
    }

    /** Queued work and outgoing email keep the brand they belong to. */
    private function configureWhiteLabel(): void
    {
        \Illuminate\Support\Facades\Context::hydrated(
            fn () => app(\App\V2\WhiteLabel\BrandContext::class)->restoreFromContext()
        );

        // The sending address stays the platform's (it is the one that can send); the name is the brand's.
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event): void {
            $brand = app(\App\V2\WhiteLabel\BrandContext::class)->current();
            $from = $event->message->getFrom()[0] ?? null;

            if (! $brand || ! $from) {
                return;
            }

            $event->message->from(new \Symfony\Component\Mime\Address($from->getAddress(), $brand->brand_name));

            if ($brand->support_email && $event->message->getReplyTo() === []) {
                $event->message->replyTo($brand->support_email);
            }
        });
    }

    /** Failed calls to outside services and logged errors feed the admin error log. */
    private function recordErrorsForAdmins(): void
    {
        Event::listen(ResponseReceived::class, [AppErrorRecorder::class, 'fromResponse']);
        Event::listen(ConnectionFailed::class, [AppErrorRecorder::class, 'fromConnectionFailure']);
        Event::listen(MessageLogged::class, [AppErrorRecorder::class, 'fromLog']);

        // Tells admins when a service we pay for is out of credits, blocked or down.
        Event::listen(ResponseReceived::class, [ProviderHealth::class, 'fromResponse']);
        Event::listen(ConnectionFailed::class, [ProviderHealth::class, 'fromConnectionFailure']);

        // So the log can say which background task hit an error.
        Queue::before(fn (JobProcessing $event) => AppErrorRecorder::setBackgroundTask($event->job->resolveName()));
        Queue::after(fn () => AppErrorRecorder::setBackgroundTask(null));
        // A failed job is reported after it ends, so its name is only dropped before the next one.
        Queue::looping(fn () => AppErrorRecorder::setBackgroundTask(null));
    }

    /** Admin-saved AI Calling settings override the env defaults. */
    private function applyAiCallingSettings(): void
    {
        try {
            app(\App\V2\Voice\AiCallingSettings::class)->applyToConfig();
        } catch (\Throwable) {
            // Database not ready (e.g. during install): keep the env defaults.
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function configureApiRateLimits(): void
    {
        RateLimiter::for('v2-auth', function ($request) {
            $key = (string) $request->ip().'|'.(string) $request->input('email');
            return [
                Limit::perMinute(10)->by($key),
            ];
        });

        RateLimiter::for('v2-extension', function ($request) {
            $user = $request->attributes->get('v2User');
            $key = $user ? 'user:'.$user->id : 'ip:'.$request->ip();

            return [
                Limit::perMinute(120)->by($key),
            ];
        });
    }

    /**
     * Laravel 13: DevCommands must be registered in application code.
     */
    protected function configureHorizonDevCommands(): void
    {
        if (! class_exists(\Illuminate\Foundation\DevCommands::class)) {
            return;
        }

        if (! class_exists(\Laravel\Horizon\Horizon::class)) {
            return;
        }

        \Illuminate\Foundation\DevCommands::artisan('horizon', 'horizon');
        \Illuminate\Foundation\DevCommands::except('queue');
    }

    /**
     * Horizon ships Unix-only `exec ...` command strings. Drop that on Windows
     * so supervisors/workers spawn via cmd.exe successfully.
     */
    protected function configureHorizonForWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        if (! class_exists(\Laravel\Horizon\WorkerCommandString::class)) {
            return;
        }

        \Laravel\Horizon\WorkerCommandString::$command = '@php artisan horizon:work';
        \Laravel\Horizon\SupervisorCommandString::$command = '@php artisan horizon:supervisor';
    }

    protected function configureHorizonSlackAlerts(): void
    {
        if (! class_exists(\Laravel\Horizon\Horizon::class)) {
            return;
        }

        $webhook = trim((string) config('services.ops.slack_webhook_url', ''));
        if ($webhook === '') {
            return;
        }

        \Laravel\Horizon\Horizon::routeSlackNotificationsTo($webhook, '#ops');
    }

    protected function configureSeoDefaults(): void
    {
        if (! function_exists('seo')) {
            return;
        }

        $appName = (string) config('app.name', 'Socifusion');

        seo()
            ->site($appName)
            ->title(default: $appName)
            ->description(default: 'LinkedIn outreach, call scheduling, and lead management.')
            ->type('website')
            ->twitter();
    }

    /**
     * Log Laravel AI provider hops (overload / rate limit / credits) before the next cover model.
     */
    protected function configureAiFailoverLogging(): void
    {
        if (! class_exists(\Laravel\Ai\Events\AgentFailedOver::class)) {
            return;
        }

        \Illuminate\Support\Facades\Event::listen(
            \Laravel\Ai\Events\AgentFailedOver::class,
            function (\Laravel\Ai\Events\AgentFailedOver $event): void {
                \Illuminate\Support\Facades\Log::info('[Soci] Laravel AI provider failover', [
                    'from_provider' => $event->provider->name(),
                    'from_model' => $event->model,
                    'reason' => $event->exception->getMessage(),
                    'agent' => $event->agent::class,
                ]);
            }
        );
    }
}
