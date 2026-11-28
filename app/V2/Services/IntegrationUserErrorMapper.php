<?php

namespace App\V2\Services;

use App\V2\Integrations\Unipile\UnipileException;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntegrationUserErrorMapper
{
    public static function forConnection(Throwable $exception, ?string $channelLabel = null): string
    {
        $message = self::customerMessage($exception, $channelLabel);

        // Platform admins also see what the service actually said.
        if ($exception instanceof UnipileException && ($user = auth()->user()) && app(EntitlementService::class)->isPlatformAdmin($user)) {
            $response = is_array($exception->context['response'] ?? null) ? $exception->context['response'] : [];
            $said = trim(implode(' — ', array_filter([
                (string) ($response['title'] ?? ''),
                (string) ($response['detail'] ?? ''),
            ]))) ?: $exception->getMessage();

            $message .= ' (Admin detail: HTTP '.$exception->statusCode.', '.mb_substr($said, 0, 240).')';
        }

        return $message;
    }

    private static function customerMessage(Throwable $exception, ?string $channelLabel): string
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
                return 'Connections are unavailable right now because of a problem on our side. Please contact support.';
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
