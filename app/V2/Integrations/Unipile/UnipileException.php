<?php

namespace App\V2\Integrations\Unipile;

use RuntimeException;

class UnipileException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        public readonly array $context = []
    ) {
        parent::__construct($message);
    }

    /** The v2 error type, e.g. "provider/invalid_authorization". Empty when the response had none. */
    public function type(): string
    {
        $response = is_array($this->context['response'] ?? null) ? $this->context['response'] : [];

        return (string) ($this->context['error_code'] ?? $response['type'] ?? '');
    }

    /**
     * Our own access to the messaging service failed (key, permissions, locked or unpaid
     * organization). It says nothing about any customer's connected account.
     */
    public function isServiceAccessError(): bool
    {
        return in_array($this->type(), [
            'api/missing_authorization',
            'api/expired_authorization',
            'api/insufficient_permissions',
            'api/inactive_subscription',
        ], true);
    }

    /** For an account lookup only: the service no longer knows this account id. */
    public function isUnknownAccount(): bool
    {
        return $this->statusCode === 404
            || ($this->statusCode === 400 && $this->type() === 'api/invalid_parameters');
    }

    public function isDisconnectedAccount(): bool
    {
        // The provider rejected the account's own sign-in: the customer has to reconnect.
        return in_array($this->type(), ['provider/invalid_authorization', 'errors/disconnected_account'], true);
    }
}
