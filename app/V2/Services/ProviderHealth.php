<?php

namespace App\V2\Services;

use App\Models\ProviderIncident;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells platform admins when a service we pay for stops working for everyone: out of credits,
 * payment blocked, key rejected, rate limited for a long time, or not reachable.
 *
 * It listens to every outside call, so each service is covered without touching its client.
 * One open incident is kept per service and problem, with a counter, and it closes itself when
 * the service answers properly again.
 */
class ProviderHealth
{
    public const OUT_OF_CREDITS = 'out_of_credits';

    public const RATE_LIMITED = 'rate_limited';

    public const AUTH_FAILED = 'auth_failed';

    public const UNREACHABLE = 'unreachable';

    /** A rate limit that has not come back for this long is treated as over. */
    public const QUIET_AFTER_HOURS = 2;

    /** Services the platform pays for, in the name admins see. Customers' own keys are not watched. */
    public const PROVIDERS = [
        'Unipile' => 'LinkedIn, Instagram, WhatsApp and email connections',
        'FullEnrich' => 'Finding emails and phone numbers',
        'Zernio' => 'Phone numbers and WhatsApp numbers',
        'Retell' => 'AI voice calls',
        'OpenAI' => 'AI replies and writing',
        'Anthropic' => 'AI replies and writing',
        'OpenRouter' => 'AI replies and writing',
        'Google Gemini' => 'AI replies and writing',
        'Skrapp' => 'Finding emails',
        'Mindcase' => 'Instagram prospect search',
        'RapidAPI' => 'Data lookups',
        'Jina' => 'Reading web pages',
    ];

    public const LABELS = [
        self::OUT_OF_CREDITS => 'Out of credits or payment needed',
        self::RATE_LIMITED => 'Rate limited',
        self::AUTH_FAILED => 'Key or sign-in rejected',
        self::UNREACHABLE => 'Cannot be reached',
    ];

    private const CREDITS_TEXT = '/insufficient[_ ]?(quota|funds|credits?|balance)|out of credits?|credits?\s+(are\s+)?(exhausted|insufficient|depleted)|no credits|quota (exceeded|exhausted)|exceeded your current quota|payment required|billing (hard )?limit|low balance/i';

    private static bool $recording = false;

    /** An outside service answered. */
    public static function fromResponse(ResponseReceived $event): void
    {
        $status = $event->response->status();

        self::safely(function () use ($event, $status): void {
            $host = (string) parse_url($event->request->url(), PHP_URL_HOST);
            $service = AppErrorRecorder::serviceName($host);
            if (! isset(self::PROVIDERS[$service])) {
                return;
            }

            if ($status < 400) {
                self::resolveWhenWorking($service);

                return;
            }

            $path = (string) parse_url($event->request->url(), PHP_URL_PATH);
            $body = mb_substr($event->response->body(), 0, 4000);
            $kind = self::classify($service, $status, $path, $body, $event->response->header('Retry-After'));
            if ($kind === null) {
                return;
            }

            $json = json_decode($body, true);
            $json = is_array($json) ? $json : [];
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];

            self::record(
                $service,
                $kind,
                self::firstText($json['title'] ?? null, $error['message'] ?? null, $json['message'] ?? null, $json['error'] ?? null, $json['error_message'] ?? null)
                    ?: trim(strip_tags($body)) ?: "{$service} answered with HTTP {$status}",
                $status,
                $event->request->method().' '.$host.$path,
                self::firstText($json['req_id'] ?? null, $event->response->header('x-request-id')),
                preg_match('#/(acc_[A-Za-z0-9_]+)#', $path, $m) === 1 ? $m[1] : '',
            );
        });
    }

    /** An outside service could not be reached at all. */
    public static function fromConnectionFailure(ConnectionFailed $event): void
    {
        self::safely(function () use ($event): void {
            $host = (string) parse_url($event->request->url(), PHP_URL_HOST);
            $service = AppErrorRecorder::serviceName($host);
            if (! isset(self::PROVIDERS[$service])) {
                return;
            }

            self::record(
                $service,
                self::UNREACHABLE,
                $event->exception->getMessage() ?: "Could not reach {$service}",
                null,
                $event->request->method().' '.$host.(string) parse_url($event->request->url(), PHP_URL_PATH),
            );
        });
    }

    /** Which problem, if any, an error answer means. Normal throttling and customer-specific failures are not one. */
    public static function classify(string $service, int $status, string $path, string $body, ?string $retryAfter = null): ?string
    {
        if ($status === 402) {
            return self::OUT_OF_CREDITS;
        }

        if (in_array($status, [400, 403, 429], true) && preg_match(self::CREDITS_TEXT, $body) === 1) {
            return self::OUT_OF_CREDITS;
        }

        if ($status === 429) {
            // Limits on one customer's connected account (LinkedIn's daily caps) are theirs alone.
            if (str_contains($path, '/acc_')) {
                return null;
            }

            return self::retryDelaySeconds($body, $retryAfter) >= 60 ? self::RATE_LIMITED : null;
        }

        // A customer's own connected account being signed out is theirs to fix, not a platform problem.
        if (in_array($status, [401, 403], true) && ! str_contains($path, '/acc_')) {
            return self::AUTH_FAILED;
        }

        return null;
    }

    private static function retryDelaySeconds(string $body, ?string $retryAfter): int
    {
        if ($retryAfter !== null && is_numeric($retryAfter)) {
            return (int) $retryAfter;
        }

        if (preg_match('/retry in (\d+)\s*(second|minute|hour|day)/i', $body, $m) === 1) {
            return (int) $m[1] * match (strtolower($m[2])) {
                'minute' => 60,
                'hour' => 3600,
                'day' => 86400,
                default => 1,
            };
        }

        return 0;
    }

    public static function record(string $service, string $kind, string $message, ?int $status = null, ?string $endpoint = null, ?string $reference = null, string $account = ''): void
    {
        $resolvable = $kind !== self::RATE_LIMITED;
        if ($resolvable) {
            Cache::put(self::openFlag($service), true, now()->addDays(30));
        }

        // A burst of identical failures is written once in a while, and counted in between.
        $debounce = "provider_health:seen:{$service}:{$kind}";
        if (! Cache::add($debounce, true, 20)) {
            Cache::add("provider_health:pending:{$service}:{$kind}", 0, 3600);
            Cache::increment("provider_health:pending:{$service}:{$kind}");

            return;
        }

        $pending = (int) Cache::pull("provider_health:pending:{$service}:{$kind}");
        $now = now();
        $message = mb_substr(trim($message), 0, 255);

        $incident = ProviderIncident::query()->open()->where('service', $service)->where('kind', $kind)->first();
        if ($incident) {
            $incident->update([
                'occurrences' => $incident->occurrences + 1 + $pending,
                'last_seen_at' => $now,
                'message' => $message,
                'http_status' => $status,
                'endpoint' => $endpoint ? mb_substr($endpoint, 0, 255) : $incident->endpoint,
                'reference' => $reference ?: $incident->reference,
                'account_id' => $account ?: $incident->account_id,
            ]);

            return;
        }

        $incident = ProviderIncident::create([
            'service' => $service,
            'kind' => $kind,
            'status' => ProviderIncident::OPEN,
            'message' => $message,
            'http_status' => $status,
            'endpoint' => $endpoint ? mb_substr($endpoint, 0, 255) : null,
            'reference' => $reference ?: null,
            'account_id' => $account ?: null,
            'occurrences' => 1 + $pending,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);

        app(OpsAlertService::class)->notify('provider_health', "{$service}: ".self::LABELS[$kind].' — '.$message, [
            'service' => $service,
            'kind' => $kind,
            'http_status' => $status,
        ]);
        $incident->update(['notified_at' => $now]);
    }

    /** The service answered properly, so any problem that stops everything is over. */
    private static function resolveWhenWorking(string $service): void
    {
        if (! Cache::has(self::openFlag($service))) {
            return;
        }

        ProviderIncident::query()->open()
            ->where('service', $service)
            ->whereIn('kind', [self::OUT_OF_CREDITS, self::AUTH_FAILED, self::UNREACHABLE])
            ->update(['status' => ProviderIncident::RESOLVED, 'resolved_at' => now()]);

        Cache::forget(self::openFlag($service));
    }

    /** An admin closing a problem by hand. */
    public static function resolve(ProviderIncident $incident): void
    {
        $incident->update(['status' => ProviderIncident::RESOLVED, 'resolved_at' => now()]);

        if (! ProviderIncident::query()->open()->where('service', $incident->service)->where('kind', '!=', self::RATE_LIMITED)->exists()) {
            Cache::forget(self::openFlag($incident->service));
        }
    }

    /** Rate limits that stopped coming back are over. */
    public static function closeQuietRateLimits(): void
    {
        ProviderIncident::query()->open()
            ->where('kind', self::RATE_LIMITED)
            ->where('last_seen_at', '<', now()->subHours(self::QUIET_AFTER_HOURS))
            ->update(['status' => ProviderIncident::RESOLVED, 'resolved_at' => now()]);
    }

    private static function openFlag(string $service): string
    {
        return 'provider_health:open:'.$service;
    }

    private static function firstText(mixed ...$values): string
    {
        foreach ($values as $value) {
            if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /** Watching must never cause a second error, or loop on itself. */
    private static function safely(callable $callback): void
    {
        if (self::$recording) {
            return;
        }

        self::$recording = true;

        try {
            $callback();
        } catch (Throwable) {
            // Nothing useful to do: the original call is still in the logs.
        } finally {
            self::$recording = false;
        }
    }
}
