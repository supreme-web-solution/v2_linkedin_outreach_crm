<?php

namespace App\V2\Services;

use App\Models\AppErrorLog;
use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\V2\Integrations\Unipile\UnipileException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * Keeps a record, for platform admins, of every failed call to an outside service and
 * every error the app logs: who hit it, what they were doing and what failed.
 *
 * Request payloads are never stored (they can hold passwords, session cookies and
 * message text), and anything that looks like a secret is masked.
 */
class AppErrorRecorder
{
    private const APP = 'App';

    private const GROUP_WITHIN_MINUTES = 60;

    private const LOG_LEVELS = ['error', 'critical', 'alert', 'emergency'];

    /** Host ending => the name shown to admins. Unlisted hosts show as themselves. */
    private const SERVICES = [
        'unipile.com' => 'Unipile',
        'retellai.com' => 'Retell',
        'zernio.com' => 'Zernio',
        'openai.com' => 'OpenAI',
        'openrouter.ai' => 'OpenRouter',
        'anthropic.com' => 'Anthropic',
        'generativelanguage.googleapis.com' => 'Google Gemini',
        'googleapis.com' => 'Google',
        'rapidapi.com' => 'RapidAPI',
        'fullenrich.com' => 'FullEnrich',
        'skrapp.io' => 'Skrapp',
        'mindcase.co' => 'Mindcase',
        'jina.ai' => 'Jina',
        'hubapi.com' => 'HubSpot',
        'klaviyo.com' => 'Klaviyo',
        'sendgrid.com' => 'SendGrid',
        'mailchimp.com' => 'Mailchimp',
        'mailerlite.com' => 'MailerLite',
        'convertkit.com' => 'ConvertKit',
        'brevo.com' => 'Brevo',
        'getresponse.com' => 'GetResponse',
        'api-us1.com' => 'ActiveCampaign',
        'resend.com' => 'Resend',
        'cloudinary.com' => 'Cloudinary',
        'amazonaws.com' => 'AWS',
        'linkedin.com' => 'LinkedIn',
    ];

    /** Controller actions admins see often, in plain words. Others use the method name. */
    private const ACTIVITIES = [
        'IntegrationWebController@index' => 'Opened Integrations',
        'IntegrationWebController@startUnipileHostedAuth' => 'Connect LinkedIn',
        'IntegrationWebController@connectUnipileCookie' => 'Connect LinkedIn with a session cookie',
        'IntegrationWebController@verifyUnipile' => 'Check the LinkedIn connection',
        'IntegrationWebController@startChannelHostedAuth' => 'Connect a channel',
        'IntegrationWebController@disconnectChannel' => 'Disconnect a channel',
        'IntegrationWebController@disconnectUnipile' => 'Disconnect LinkedIn',
        'OnboardingWebController@connect' => 'Connect a channel during onboarding',
        'LeadController@search' => 'Search for leads',
        'LeadsWebController@searchLinkedIn' => 'Pull LinkedIn leads',
        'LeadsWebController@linkedInLocations' => 'Look up a LinkedIn search location',
        'UnifiedInboxWebController@send' => 'Send an inbox message',
    ];

    private static ?string $backgroundTask = null;

    private static bool $recording = false;

    /** @var list<int> */
    private static array $ignoredStatuses = [];

    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $recorded = null;

    public static function setBackgroundTask(?string $jobClass): void
    {
        self::$backgroundTask = $jobClass;
    }

    /**
     * Runs a lookup where some failure statuses are a normal answer, not an error.
     *
     * @template T
     *
     * @param  list<int>  $statuses
     * @param  callable(): T  $callback
     * @return T
     */
    public static function ignoring(array $statuses, callable $callback): mixed
    {
        $before = self::$ignoredStatuses;
        self::$ignoredStatuses = $statuses;

        try {
            return $callback();
        } finally {
            self::$ignoredStatuses = $before;
        }
    }

    /** An outside service answered with an error. */
    public static function fromResponse(ResponseReceived $event): void
    {
        $status = $event->response->status();

        if ($status < 400 || in_array($status, self::$ignoredStatuses, true)) {
            return;
        }

        self::safely(function () use ($event, $status): void {
            [$host, $path] = self::target($event->request->url());
            $body = self::readableBody($event->response);
            $json = json_decode($body, true);
            $json = is_array($json) ? $json : [];
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];
            $service = self::serviceName($host);

            $title = self::firstText($json['title'] ?? null, $error['message'] ?? null, $json['message'] ?? null, $json['error'] ?? null, $json['error_message'] ?? null)
                ?: "{$service} answered with HTTP {$status}";
            $detail = self::firstText($json['detail'] ?? null, $json === [] ? strip_tags($body) : null);
            // Sign-in routes can echo what was submitted, so only the title is kept for them.
            if (preg_match('#/(o?auth\d?|token|login)(/|$)#i', $path) === 1) {
                $detail = '';
            }

            self::store([
                'source' => $service,
                'status' => $status,
                'error_type' => self::firstText($json['type'] ?? null, $error['type'] ?? null, $error['code'] ?? null, $json['code'] ?? null),
                'title' => $title,
                'detail' => $detail,
                'endpoint' => $event->request->method().' '.$host.$path,
                'reference' => self::firstText($json['req_id'] ?? null, $event->response->header('x-request-id')),
                'account_id' => self::accountIdFrom($path),
            ]);
        });
    }

    /** An outside service could not be reached at all. */
    public static function fromConnectionFailure(ConnectionFailed $event): void
    {
        self::safely(function () use ($event): void {
            [$host, $path] = self::target($event->request->url());
            $service = self::serviceName($host);

            self::store([
                'source' => $service,
                'status' => null,
                'error_type' => 'connection_failed',
                'title' => "Could not reach {$service}",
                'detail' => $event->exception->getMessage(),
                'endpoint' => $event->request->method().' '.$host.$path,
                'account_id' => self::accountIdFrom($path),
            ]);
        });
    }

    /** Anything the app logs as an error, or warns about with an error attached. */
    public static function fromLog(MessageLogged $event): void
    {
        $context = $event->context;
        $exception = ($context['exception'] ?? null) instanceof Throwable ? $context['exception'] : null;
        $error = self::firstText($exception?->getMessage(), $context['error'] ?? null);

        $isError = in_array($event->level, self::LOG_LEVELS, true)
            || ($event->level === 'warning' && ($exception !== null || $error !== ''));

        if (! $isError || self::alreadyRecorded($event->message, $exception, $error)) {
            return;
        }

        self::safely(function () use ($event, $context, $exception, $error): void {
            $where = $exception
                ? class_basename($exception).' at '.Str::after($exception->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$exception->getLine()
                : '';

            self::store([
                'source' => self::APP,
                'status' => $exception instanceof UnipileException ? $exception->statusCode : null,
                'error_type' => $exception ? class_basename($exception) : $event->level,
                'title' => $error ?: (string) $event->message,
                'detail' => trim(($error !== '' && $error !== $event->message ? $event->message."\n" : '').$where),
                'user_id' => $context['user_id'] ?? $context['userId'] ?? null,
                'channel' => $context['channel'] ?? null,
                'account_id' => $context['account_id'] ?? '',
            ]);
        });

        if ($exception !== null) {
            self::$recorded ??= new WeakMap;
            self::$recorded[$exception] = true;
        }
    }

    /** A sign-in that failed on the provider's page and came back as a redirect. */
    public static function recordFailedSignIn(string $channel, string $type, string $title, string $detail): void
    {
        self::safely(fn () => self::store([
            'source' => 'Unipile',
            'status' => null,
            'error_type' => $type ?: 'sign_in_failed',
            'title' => $title ?: 'Sign-in was not completed',
            'detail' => $detail,
            'channel' => $channel,
        ]));
    }

    /** True for log lines that only repeat a failed call or an error already on record. */
    private static function alreadyRecorded(string $message, ?Throwable $exception, string $error): bool
    {
        return str_starts_with($message, '[Unipile] ✗')
            || $exception instanceof RequestException
            || $exception instanceof ConnectionException
            || ($exception instanceof UnipileException && isset($exception->context['method']))
            || ($exception !== null && isset(self::$recorded[$exception]))
            || Str::startsWith($error, ['Messaging error (HTTP', 'HTTP request returned status code', 'cURL error']);
    }

    /** Tracking an error must never cause a second one, or loop on itself. */
    private static function safely(callable $callback): void
    {
        if (self::$recording) {
            return;
        }

        self::$recording = true;

        try {
            $callback();
        } catch (Throwable) {
            // Nothing useful to do: the original error is still in the application log.
        } finally {
            self::$recording = false;
        }
    }

    /** @param  array<string, mixed>  $error */
    private static function store(array $error): void
    {
        $route = request()->route();
        $accountId = self::firstText($error['account_id'] ?? null);
        $account = self::accountFor($accountId);

        $userId = $error['user_id'] ?? null;
        $user = auth()->user()
            ?? (is_numeric($userId) ? User::query()->find((int) $userId) : null)
            ?? ($account ? User::query()->find($account->user_id) : null);

        $channel = self::firstText($error['channel'] ?? null, $route?->parameter('channel'), $route?->parameter('platform'), $account?->provider);

        $row = [
            'source' => self::cut($error['source'], 64) ?? self::APP,
            'user_id' => $user?->id,
            'organization_id' => $user?->current_organization_id,
            'activity' => self::cut(self::activity(), 191) ?? 'Unknown activity',
            'page' => $route && self::$backgroundTask === null
                ? self::cut(request()->method().' /'.ltrim(self::maskPath(request()->path()), '/'), 255)
                : null,
            'channel' => self::cut($channel, 32),
            'account_id' => self::cut($accountId, 191),
            'status' => $error['status'],
            'error_type' => self::cut($error['error_type'] ?? '', 120),
            'title' => self::cut(self::scrub((string) $error['title']), 255) ?? 'Unknown error',
            'detail' => self::cut(self::scrub((string) ($error['detail'] ?? '')), 2000),
            'endpoint' => self::cut($error['endpoint'] ?? '', 255),
            'reference' => self::cut($error['reference'] ?? '', 64),
        ];

        // Numbers are ignored so "lead 41 failed" and "lead 42 failed" count as one problem.
        $row['fingerprint'] = sha1((string) preg_replace('/\d+/', '#', implode('|', [
            $row['source'], $row['activity'], $row['channel'], $row['status'],
            $row['error_type'], $row['title'], $row['endpoint'],
        ])).'|'.$row['user_id']);

        $recent = AppErrorLog::query()
            ->where('fingerprint', $row['fingerprint'])
            ->where('last_seen_at', '>=', now()->subMinutes(self::GROUP_WITHIN_MINUTES))
            ->latest('id')
            ->first();

        if ($recent !== null) {
            $recent->increment('occurrences', 1, [
                'last_seen_at' => now(),
                'reference' => $row['reference'],
                'detail' => $row['detail'],
            ]);

            return;
        }

        AppErrorLog::query()->create($row + ['occurrences' => 1, 'last_seen_at' => now()]);
    }

    private static function activity(): string
    {
        if (self::$backgroundTask !== null) {
            return 'Background task: '.Str::headline(Str::replaceEnd('Job', '', class_basename(self::$backgroundTask)));
        }

        $route = request()->route();
        $action = $route?->getActionName();

        if ($action && str_contains($action, '@')) {
            $short = class_basename($action);

            return self::ACTIVITIES[$short]
                ?? Str::headline(str_replace(['WebController', 'Controller'], '', Str::before($short, '@')))
                    .': '.Str::headline(Str::after($short, '@'));
        }

        if ($route) {
            return 'Visited /'.ltrim($route->uri(), '/');
        }

        if (app()->runningInConsole() && isset($_SERVER['argv'][1]) && ! str_starts_with($_SERVER['argv'][1], '-')) {
            return 'Scheduled task: '.$_SERVER['argv'][1];
        }

        return 'Unknown activity';
    }

    /** @return array{0: string, 1: string} host and masked path, without the query string */
    private static function target(string $url): array
    {
        return [
            (string) parse_url($url, PHP_URL_HOST),
            self::maskPath((string) parse_url($url, PHP_URL_PATH)),
        ];
    }

    /** Some services put keys or tokens in the path. Connected account ids are kept. */
    private static function maskPath(string $path): string
    {
        return implode('/', array_map(static function (string $segment): string {
            if (str_starts_with($segment, 'acc_')) {
                return $segment;
            }

            $looksSecret = (str_starts_with($segment, 'bot') && str_contains($segment, ':'))
                || (strlen($segment) >= 20 && preg_match('/\d/', $segment) === 1 && preg_match('/[A-Za-z]/', $segment) === 1);

            return $looksSecret ? '{hidden}' : $segment;
        }, explode('/', $path)));
    }

    private static function scrub(string $text): string
    {
        // Database errors quote the whole statement, including the values.
        $text = (string) preg_replace('/\s*\((?=Connection: |SQL: ).*?SQL: .*\)/s', '', $text);

        return (string) preg_replace([
            '#(https?://[^\s?"\']+)\?[^\s"\']+#i',
            '/\bBearer\s+\S+/i',
            '/\b(sk|rk|pk|key|re|whsec)[-_][A-Za-z0-9_\-*]{16,}/',
            '/\b(password|passwd|access_token|refresh_token|api_?key|secret|li_at|cookie)(["\']?\s*[:=]\s*["\']?)[^"\'\s,&}]+/i',
            '/\b(?!acc_)[A-Za-z0-9_\-]{40,}\b/',
        ], [
            '$1',
            'Bearer [hidden]',
            '[hidden]',
            '$1$2[hidden]',
            '[hidden]',
        ], $text);
    }

    private static function serviceName(string $host): string
    {
        foreach (self::SERVICES as $ending => $name) {
            if ($host === $ending || str_ends_with($host, '.'.$ending)) {
                return $name;
            }
        }

        if ($host === parse_url((string) config('services.unipile.base_url'), PHP_URL_HOST)) {
            return 'Unipile';
        }

        return $host !== '' ? $host : 'Outside service';
    }

    /** A streamed reply can only be read once, so it is left for the caller. */
    private static function readableBody(Response $response): string
    {
        return $response->toPsrResponse()->getBody()->isSeekable()
            ? mb_substr($response->body(), 0, 20000)
            : '';
    }

    private static function accountIdFrom(string $path): string
    {
        return preg_match('#/(acc_[A-Za-z0-9_]+)#', $path, $match) === 1 ? $match[1] : '';
    }

    private static function accountFor(string $accountId): ?V2IntegrationAccount
    {
        if ($accountId === '') {
            return null;
        }

        return V2IntegrationAccount::query()
            ->where('provider_account_id', $accountId)
            ->orWhere('meta->unipile_account_id', $accountId)
            ->orWhere('meta->cleared_stale_unipile_id', $accountId)
            ->first();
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

    private static function cut(mixed $value, int $length): ?string
    {
        $value = trim(mb_scrub((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
