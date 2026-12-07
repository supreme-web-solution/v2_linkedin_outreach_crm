<?php

namespace App\V2\Services;

use App\Models\User;

class EntitlementService
{
    /** @var list<string> */
    public const ALL = ['FE', 'Bundle', 'Reseller', 'AffiliateCampaignVault', 'ProfitMultiplier', 'AiCalling', 'WhiteLabel',
        'WhiteLabelLicense', 'AffiliateOffers', 'FeatureRequest', 'VipSession', 'BlueprintVault', 'DfyAgencyAccelerator'];

    public function isPlatformAdmin(User $user): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        $emails = config('billing.platform_admin_emails', []);

        return in_array(strtolower($user->email), array_map('strtolower', $emails), true);
    }

    public function isReseller(User $user): bool
    {
        return $this->hasAny($user, ['Reseller', 'Bundle']) || $this->isPlatformAdmin($user);
    }

    /** Per account: the enterprise purchase or a platform admin switches it on. Reseller and Bundle do not. */
    public function canWhiteLabel(User $user): bool
    {
        return $this->has($user, 'WhiteLabel');
    }

    public function has(User $user, string $entitlement): bool
    {
        if ($this->isPlatformAdmin($user)) {
            return true;
        }

        return in_array($entitlement, $this->list($user), true);
    }

    /**
     * @param list<string> $entitlements
     */
    public function hasAny(User $user, array $entitlements): bool
    {
        if ($this->isPlatformAdmin($user)) {
            return true;
        }

        foreach ($entitlements as $entitlement) {
            if ($this->has($user, $entitlement)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function list(User $user): array
    {
        $stored = is_array($user->entitlements) ? $user->entitlements : [];

        return array_values(array_unique(array_filter($stored, fn ($e) => is_string($e) && $e !== '')));
    }

    /**
     * @param list<string> $entitlements
     */
    public function grant(User $user, array $entitlements): void
    {
        $merged = array_values(array_unique(array_merge($this->list($user), $entitlements)));
        $user->forceFill(['entitlements' => $merged])->save();
    }

    /**
     * @param list<string> $entitlements
     */
    public function revoke(User $user, array $entitlements): void
    {
        $remaining = array_values(array_diff($this->list($user), $entitlements));
        $user->forceFill(['entitlements' => $remaining])->save();
    }

    /** AI Calling is an add-on: AiCalling or Bundle (platform admins always). Open when billing is not enforced. */
    public function canAccessAiCalling(User $user): bool
    {
        if (! config('billing.require_entitlement', true)) {
            return true;
        }

        return $this->hasAny($user, ['AiCalling', 'Bundle']);
    }

    public function canAccessCrm(User $user): bool
    {
        if (! config('billing.require_entitlement', true)) {
            return true;
        }

        if ($this->isPlatformAdmin($user)) {
            return true;
        }

        return $this->has($user, 'FE') || $this->has($user, 'Bundle');
    }

    /**
     * Org-level API capabilities for workspace owners (extension + v2 API).
     *
     * @return list<string>
     */
    public function orgCapabilitiesFor(User $user): array
    {
        if ($this->canAccessCrm($user)) {
            return ['*'];
        }

        return [];
    }
}
