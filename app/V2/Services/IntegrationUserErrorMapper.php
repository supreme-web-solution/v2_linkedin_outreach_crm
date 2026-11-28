<?php

namespace App\V2\Services;

use App\V2\Integrations\Unipile\UnipileException;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntegrationUserErrorMapper
{
    public static function forConnection(Throwable $exception, ?string $channelLabel = null): string
    {
        $channel = $channelLabel !== null && $channelLabel !== ''
            ? $channelLabel
            : 'This channel';

        if ($exception instanceof UnipileException) {
            $type = $exception->type();
            $status = $exception->statusCode;

            if ($type === 'errors/subscription_required') {
                return 'This integration requires an active subscription. Please contact your administrator.';
            }

            if ($exception->isServiceAccessError()) {
                // Customers are not told why; the reason is in the log.
                return 'Connection could not be completed. Please try again or contact your administrator.';
            }

            if ($type === 'api/account_restricted') {
                return "{$channel} has restricted this account. Please contact support.";
            }

            if ($type === 'api/already_exists') {
                return "This {$channel} account is already connected. Disconnect it first, then try again.";
            }

            if ($status === 429) {
                return 'Too many attempts. Please wait a few minutes and try again.';
            }

            if ($status === 402) {
                return 'This integration requires an active subscription. Please contact your administrator.';
            }

            if ($status === 403) {
                return 'You do not have permission to connect this integration. Please contact your administrator.';
            }

            if ($status === 400) {
                return "{$channel} could not be connected due to a configuration issue. Please contact your administrator.";
            }

            if ($status === 401) {
                return "{$channel} did not accept the sign-in. Please try again.";
            }

            if ($status >= 500) {
                return 'The integration service is temporarily unavailable. Please try again in a few minutes.';
            }
        }

        $message = strtolower($exception->getMessage());

        if (str_contains($message, 'subscription_required') || str_contains($message, 'subscription required')) {
            return 'This integration requires an active subscription. Please contact your administrator.';
        }

        if (str_contains($message, 'api key is missing')) {
            return 'Integrations are not configured on this server. Please contact your administrator.';
        }

        return "{$channel} could not be connected. Please try again or contact your administrator if the problem continues.";
    }

    /** What a customer sees when pulling LinkedIn leads fails. */
    public static function forLeadSearch(Throwable $exception): string
    {
        if ($exception instanceof UnipileException) {
            if ($exception->isServiceAccessError()) {
                return self::forConnection($exception, 'LinkedIn');
            }

            if ($exception->statusCode === 429) {
                return 'LinkedIn is limiting searches right now. Please wait a few minutes and try again.';
            }

            if ($exception->statusCode === 401) {
                return 'Your LinkedIn account needs to be reconnected on the Integrations page.';
            }

            if ($exception->statusCode === 404) {
                return 'Nothing was found at that address. Check the link and try again.';
            }
        }

        return 'The LinkedIn search could not be completed. Please try again in a few minutes.';
    }

    public static function log(Throwable $exception, string $action, array $context = []): void
    {
        $payload = [
            'action' => $action,
            'error' => $exception->getMessage(),
        ];

        if ($exception instanceof UnipileException) {
            $payload['status'] = $exception->statusCode;
            $payload['error_code'] = $exception->context['error_code'] ?? null;
            if (is_array($exception->context['response'] ?? null)) {
                $response = $exception->context['response'];
                $payload['title'] = $response['title'] ?? null;
                $detail = (string) ($response['detail'] ?? '');
                $payload['detail'] = strlen($detail) > 500 ? substr($detail, 0, 500).'…' : $detail;
            }
        }

        Log::error('[Integrations] '.$action, array_merge($payload, $context));
    }
}
