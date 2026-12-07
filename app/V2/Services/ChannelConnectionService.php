<?php

namespace App\V2\Services;

use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\V2\Integrations\ProviderManager;
use App\V2\Integrations\Unipile\UnipileException;
use App\V2\Outreach\OutreachChannelRegistry;
use Illuminate\Http\Request;

class ChannelConnectionService
{
    public function __construct(private readonly ProviderManager $providerManager)
    {
    }

    public function isUnipileConfigured(): bool
    {
        return ! empty(config('services.unipile.api_key'))
            && ! empty(config('services.unipile.base_url'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function summarizeForUser(User $user, ?array $onlyChannelKeys = null): array
    {
        $channelMap = OutreachChannelRegistry::channels();
        if ($onlyChannelKeys !== null) {
            $channelMap = array_intersect_key(
                $channelMap,
                array_flip($onlyChannelKeys),
            );
        }

        $providers = array_values(array_unique(array_map(
            fn (array $meta) => (string) $meta['integration_provider'],
            $channelMap,
        )));

        $accounts = V2IntegrationAccount::query()
            ->where('user_id', $user->id)
            ->whereIn('provider', $providers)
            ->latest('id')
            ->get()
            ->unique('provider');

        $byProvider = $accounts->keyBy('provider');
        $summary = [];

        foreach ($channelMap as $channelKey => $meta) {
            $provider = (string) $meta['integration_provider'];
            $account = $byProvider->get($provider);
            $connected = $account !== null && $account->status === 'active';

            $summary[] = [
                'channel' => $channelKey,
                'label' => $meta['label'],
                'provider' => $provider,
                'connected' => $connected,
                'status' => $account?->status ?? 'missing',
                'live_status' => $account?->meta['live_status'] ?? null,
                'email' => $account?->meta['email'] ?? null,
                'account_name' => $account?->meta['account_name'] ?? null,
                'disconnect_reason' => $account?->meta['disconnect_reason'] ?? null,
                'quiet_until' => $account?->meta['quiet_until'] ?? null,
                'warmup_until' => $account?->meta['warmup_until'] ?? null,
                'integration_account_id' => $account?->id,
                'reconnect_url' => '/integrations',
            ];
        }

        return $summary;
    }

    /**
     * Connected channels for outreach sequence builder (messaging/social only — not calendars).
     *
     * @return array<int, array<string, mixed>>
     */
    public function summarizeSequenceForUser(User $user): array
    {
        return $this->summarizeForUser($user, OutreachChannelRegistry::sequenceChannelKeys());
    }

    /**
     * @return array<string, mixed>
     */
    public function createHostedAuthLink(
        User $user,
        string $channelKey,
        ?Request $request = null,
        string $successPath = '/integrations?connected=1',
        string $failPath = '/integrations?error=1',
        bool $newAccount = false,
    ): array {
        $channel = OutreachChannelRegistry::channels()[$channelKey] ?? null;
        if ($channel === null) {
            throw new \InvalidArgumentException("Unknown channel: {$channelKey}");
        }

        $hostedProvider = (string) ($channel['unipile_hosted_provider'] ?? $channel['unipile_providers'][0] ?? 'LINKEDIN');
        $base = rtrim($request?->getSchemeAndHttpHost() ?? config('app.url'), '/');
        $orgId = (int) ($user->current_organization_id ?? 0);

        $context = [
            'name' => (string) $user->id,
            'state' => 'uid:'.$user->id.':channel:'.$channelKey,
            'provider' => $hostedProvider,
            'organization_id' => $orgId,
            'success_redirect_url' => $base.$successPath,
            'failure_redirect_url' => $base.$failPath,
            'notify_url' => app(\App\V2\WhiteLabel\BrandContext::class)->callbackBaseUrl($request).(string) config('services.unipile.webhook_callback_path', '/unipile/callback'),
        ];

        $existing = V2IntegrationAccount::query()
            ->where('user_id', $user->id)
            ->where('provider', $channel['integration_provider'])
            ->latest('id')
            ->first();

        // Signing in again only accepts the account that is already linked. To switch to a
        // different one, start a fresh sign-in: once it succeeds the old link is released.
        $context = $newAccount
            ? $context + ['type' => 'create']
            : $this->appendHostedAuthReconnect($context, $existing, $channelKey);
        $context = app(HostedAuthLocationService::class)
            ->applyToContext($context, $user, $request, $hostedProvider);

        return $this->providerManager->account(
            $this->providerManager->defaultProvider()
        )->createHostedAuthLink($context);
    }

    public function findAccount(int $userId, string $channelKey): ?V2IntegrationAccount
    {
        $channel = OutreachChannelRegistry::channels()[$channelKey] ?? null;
        if ($channel === null) {
            return null;
        }

        return V2IntegrationAccount::query()
            ->where('user_id', $userId)
            ->where('provider', $channel['integration_provider'])
            ->where('status', 'active')
            ->latest('id')
            ->first();
    }

    public function completeHostedConnection(User $user, string $unipileAccountId, ?string $channelKey = null): V2IntegrationAccount
    {
        $takenByAnotherUser = V2IntegrationAccount::query()
            ->where('user_id', '!=', $user->id)
            ->where('provider_account_id', $unipileAccountId)
            ->exists();

        if ($takenByAnotherUser) {
            throw new \InvalidArgumentException('This connection belongs to another user.');
        }

        $accountData = $this->providerManager->account(
            $this->providerManager->defaultProvider()
        )->getAccount($unipileAccountId);

        // Unipile v2 uses `provider`; v1 used `type`.
        $unipileType = (string) ($accountData['provider'] ?? $accountData['type'] ?? '');

        if ($channelKey === null || $channelKey === '') {
            $channelKey = OutreachChannelRegistry::channelKeyForUnipileType($unipileType);
        }

        if ($channelKey === null || $channelKey === '') {
            throw new \InvalidArgumentException("Cannot map Unipile account type {$unipileType} to a channel.");
        }

        $payload = array_merge($accountData, [
            'account_id' => $unipileAccountId,
            'id' => $unipileAccountId,
            'provider' => $unipileType,
            'type' => strtoupper($unipileType),
            'email' => $this->extractEmailFromAccountPayload($accountData),
        ]);

        return $this->persistFromUnipilePayload($user->id, $channelKey, $payload);
    }

    public function persistFromUnipilePayload(int $userId, string $channelKey, array $payload): V2IntegrationAccount
    {
        $channel = OutreachChannelRegistry::channels()[$channelKey] ?? null;
        if ($channel === null) {
            throw new \InvalidArgumentException("Unknown channel: {$channelKey}");
        }

        $unipileId = (string) ($payload['account_id'] ?? $payload['id'] ?? '');
        $providerType = strtoupper((string) ($payload['provider'] ?? $payload['type'] ?? ''));
        $email = $payload['email'] ?? $this->extractEmailFromAccountPayload($payload);

        $existing = V2IntegrationAccount::query()
            ->where('user_id', $userId)
            ->where('provider', $channel['integration_provider'])
            ->latest('id')
            ->first();

        $previousUnipileId = $existing?->getUnipileAccountId();
        $existingMeta = is_array($existing?->meta) ? $existing->meta : [];
        $meta = array_merge($existingMeta, [
            'unipile_account_id' => $unipileId,
            'unipile_type' => $providerType,
            'connection_method' => 'hosted',
            'connected_at' => now()->toIso8601String(),
            'live_status' => 'connected',
            'email' => $email,
            'account_name' => $payload['name'] ?? null,
            'channel_key' => $channelKey,
        ]);

        if ($channelKey === 'instagram') {
            $warmupDays = max(1, (int) config('services.unipile_pacing.instagram_warmup_days', 7));
            $quietHours = max(0, (int) config('services.unipile_pacing.instagram_quiet_hours_after_connect', 12));
            $meta['warmup_until'] = now()->addDays($warmupDays)->toIso8601String();
            $meta['quiet_until'] = $quietHours > 0
                ? now()->addHours($quietHours)->toIso8601String()
                : null;
        }

        $account = V2IntegrationAccount::query()->updateOrCreate(
            [
                'user_id' => $userId,
                'provider' => $channel['integration_provider'],
            ],
            [
                'provider_account_id' => $unipileId !== '' ? $unipileId : 'pending',
                'status' => 'active',
                'meta' => $meta,
                'last_synced_at' => now(),
            ]
        );

        if ($previousUnipileId && $unipileId !== '' && $previousUnipileId !== $unipileId) {
            $this->releaseRemoteUnipileAccount($previousUnipileId);
        }

        return $account;
    }

    public function releaseRemoteUnipileAccount(?string $unipileAccountId): void
    {
        $unipileAccountId = trim((string) $unipileAccountId);
        if ($unipileAccountId === '') {
            return;
        }

        try {
            $this->providerManager->account(
                $this->providerManager->defaultProvider()
            )->disconnectAccount($unipileAccountId);
        } catch (\Throwable) {
            // Unipile account may already be gone — local row is still updated.
        }
    }

    /**
     * Only use hosted-auth reconnect when the remote Unipile account still exists.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function appendHostedAuthReconnect(array $context, ?V2IntegrationAccount $existing, string $channelKey): array
    {
        $unipileAccountId = trim((string) ($existing?->getUnipileAccountId() ?? $existing?->meta['cleared_stale_unipile_id'] ?? ''));
        if ($unipileAccountId === '') {
            $context['type'] = 'create';

            return $context;
        }

        try {
            $this->providerManager->account(
                $this->providerManager->defaultProvider()
            )->getAccount($unipileAccountId);
        } catch (UnipileException $e) {
            if (! $e->isUnknownAccount()) {
                throw $e;
            }

            \Illuminate\Support\Facades\Log::info('[Connect] Hosted auth using create flow — remote account missing', [
                'channel' => $channelKey,
                'account_id' => $unipileAccountId,
                'error' => $e->getMessage(),
            ]);

            if ($existing !== null) {
                $this->clearStaleLocalUnipileAccount($existing, $unipileAccountId);
            }

            $context['type'] = 'create';

            return $context;
        }

        $context['type'] = 'reconnect';
        $context['account_id'] = $unipileAccountId;
        $context['reconnect_account'] = $unipileAccountId;

        return $context;
    }

    private function clearStaleLocalUnipileAccount(V2IntegrationAccount $account, string $staleId): void
    {
        $meta = is_array($account->meta) ? $account->meta : [];
        unset($meta['unipile_account_id']);

        $account->update([
            'status' => 'disconnected',
            'meta' => array_merge($meta, [
                'live_status' => 'disconnected',
                'disconnect_reason' => 'Remote Unipile account no longer exists',
                'cleared_stale_unipile_id' => $staleId,
                'cleared_at' => now()->toIso8601String(),
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractEmailFromAccountPayload(array $payload): ?string
    {
        $params = $payload['connection_params'] ?? [];
        if (is_array($params)) {
            $mail = $params['mail'] ?? null;
            if (is_array($mail)) {
                foreach (['username', 'email', 'address'] as $key) {
                    if (! empty($mail[$key]) && is_string($mail[$key])) {
                        return $mail[$key];
                    }
                }
            }
            if (! empty($params['email']) && is_string($params['email'])) {
                return $params['email'];
            }
        }

        $name = $payload['name'] ?? null;
        if (is_string($name) && str_contains($name, '@')) {
            return $name;
        }

        return null;
    }

    public function disconnect(User $user, string $channelKey): void
    {
        $channel = OutreachChannelRegistry::channels()[$channelKey] ?? null;
        if ($channel === null) {
            throw new \InvalidArgumentException("Unknown channel: {$channelKey}");
        }

        $account = V2IntegrationAccount::query()
            ->where('user_id', $user->id)
            ->where('provider', $channel['integration_provider'])
            ->first();

        if ($account === null) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
        }

        $unipileId = $account->getUnipileAccountId();

        if ($unipileId) {
            $this->releaseRemoteUnipileAccount($unipileId);
        }

        $account->update([
            'status' => 'disconnected',
            'meta' => array_merge(is_array($account->meta) ? $account->meta : [], [
                'live_status' => 'disconnected',
                'disconnected_at' => now()->toIso8601String(),
            ]),
        ]);
    }
}
