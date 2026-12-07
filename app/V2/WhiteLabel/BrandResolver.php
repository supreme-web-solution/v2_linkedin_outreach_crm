<?php

namespace App\V2\WhiteLabel;

use App\Models\User;
use App\Models\V2TeamInvite;
use App\Models\WhiteLabel;
use App\V2\Services\EntitlementService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Answers "which brand is this host?" and "who belongs to this brand?". */
class BrandResolver
{
    public const CACHE_SECONDS = 300;

    public function __construct(private readonly EntitlementService $entitlements) {}

    public static function forget(?string $host): void
    {
        if ($host) {
            Cache::forget(self::cacheKey($host));
        }
    }

    private static function cacheKey(string $host): string
    {
        return 'white-label:host:'.$host;
    }

    /** Platform hostnames never resolve to a customer brand. */
    public function isPlatformHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || $host === strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))
            || in_array($host, (array) config('whitelabel.app_hosts'), true);
    }

    public function forHost(string $host): ?WhiteLabel
    {
        $host = strtolower(rtrim($host, '.'));

        if ($host === '' || strlen($host) > 191 || $this->isPlatformHost($host)) {
            return null;
        }

        // Only hits are cached, so made-up hostnames cannot fill the cache.
        $attributes = Cache::get(self::cacheKey($host));

        if (! is_array($attributes)) {
            $brand = WhiteLabel::query()->where('verified_domain', $host)->first();

            if (! $brand || ! $this->ownerMayUse($brand)) {
                return null;
            }

            $attributes = $brand->getAttributes();
            Cache::put(self::cacheKey($host), $attributes, self::CACHE_SECONDS);
        }

        return (new WhiteLabel)->newFromBuilder($attributes);
    }

    /** The brand a person belongs to, if it has a verified domain: used for emails and links. */
    public function forUser(User $user): ?WhiteLabel
    {
        $ownerIds = [$user->id, $user->created_by];

        if ($user->current_organization_id) {
            $owners = DB::table('v2_organization_user as m')
                ->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.organization_id', $user->current_organization_id)
                ->where('m.role', 'owner')
                ->get(['u.id', 'u.created_by']);

            foreach ($owners as $owner) {
                $ownerIds[] = $owner->id;
                $ownerIds[] = $owner->created_by;
            }
        }

        $ownerIds = array_values(array_unique(array_map('intval', array_filter($ownerIds))));

        // Nearest first: their own brand, then their reseller's, then their workspace's.
        return WhiteLabel::query()
            ->whereIn('owner_user_id', $ownerIds)
            ->whereNotNull('verified_domain')
            ->get()
            ->sortBy(fn (WhiteLabel $brand) => array_search((int) $brand->owner_user_id, $ownerIds, true))
            ->first(fn (WhiteLabel $brand) => $this->ownerMayUse($brand) && $this->isMember($brand, $user));
    }

    /**
     * Who may sign in on a brand's domain: its owner, the accounts the owner created, people in
     * those accounts' workspaces, and people they have invited.
     */
    public function isMember(WhiteLabel $brand, User $user): bool
    {
        if ((int) $user->id === (int) $brand->owner_user_id) {
            return true;
        }

        $accountIds = $this->accountIds($brand);

        if (in_array((int) $user->id, $accountIds, true)) {
            return true;
        }

        $inWorkspace = DB::table('v2_organization_user')
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereIn('organization_id', $this->organizationIds($accountIds))
            ->exists();

        return $inWorkspace || $this->hasPendingInvite($brand, (string) $user->email);
    }

    public function hasPendingInvite(WhiteLabel $brand, string $email): bool
    {
        return V2TeamInvite::query()
            ->whereRaw('lower(invitee_email) = ?', [strtolower(trim($email))])
            ->where('status', 'pending')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('organization_id', $this->organizationIds($this->accountIds($brand)))
            ->exists();
    }

    public function ownerMayUse(WhiteLabel $brand): bool
    {
        $owner = User::query()->find($brand->owner_user_id);

        return $owner !== null && $this->entitlements->canWhiteLabel($owner);
    }

    public function ownedByPlatformAdmin(WhiteLabel $brand): bool
    {
        $owner = User::query()->find($brand->owner_user_id);

        return $owner !== null && $this->entitlements->isPlatformAdmin($owner);
    }

    /** @return list<int> */
    private function accountIds(WhiteLabel $brand): array
    {
        $owner = User::query()->find($brand->owner_user_id);
        $ids = [(int) $brand->owner_user_id];

        // The platform owner is recorded as the creator of every direct customer; that is not membership.
        if ($owner && ! $this->entitlements->isPlatformAdmin($owner)) {
            $ids = array_merge($ids, User::query()->where('created_by', $owner->id)->pluck('id')->all());
        }

        return array_map('intval', $ids);
    }

    /**
     * Workspaces owned by these accounts.
     *
     * @param  list<int>  $accountIds
     * @return list<int>
     */
    private function organizationIds(array $accountIds): array
    {
        return DB::table('v2_organization_user')
            ->whereIn('user_id', $accountIds)
            ->where('role', 'owner')
            ->pluck('organization_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
