<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\V2UserActivity;
use App\V2\Campaign\CampaignLinkedInGuard;
use App\V2\Services\ChannelConnectionService;
use App\V2\Services\DailyEnrichmentQuotaService;
use App\V2\Services\EntitlementService;
use App\V2\Services\InboxUnreadService;
use App\V2\WhiteLabel\BrandContext;
use App\V2\Outreach\OutreachChannelRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        $entitlements = app(EntitlementService::class);

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'brand' => $this->brand(),
            'auth' => [
                'user' => $user,
            ],
            'entitlements' => $user ? $entitlements->list($user) : [],
            'isPlatformAdmin' => $user ? $entitlements->isPlatformAdmin($user) : false,
            'aiCallingEnabled' => $user ? $entitlements->canAccessAiCalling($user) : false,
            'isReseller' => $user ? $entitlements->isReseller($user) : false,
            'showAdminPages' => $user && $entitlements->isPlatformAdmin($user) && $this->adminPagesOpen(),
            'upgradePages' => $user ? collect(config('billing.upgrade_pages', []))
                ->filter(fn (array $page, string $key) => $entitlements->has($user, $key))
                ->map(fn (array $page) => ['title' => $page['title'], 'href' => '/upgrades/'.$page['slug'], 'key' => $page['component']])
                ->values()->all() : [],
            'canWhiteLabel' => $user ? $entitlements->canWhiteLabel($user) : false,
            'isImpersonating' => (bool) session('impersonator_id'),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'linkedinConnection' => fn () => $user
                ? app(CampaignLinkedInGuard::class)->connectionSummary($user)
                : null,
            'connectedChannels' => fn () => $user
                ? app(ChannelConnectionService::class)->summarizeForUser($user)
                : [],
            'enabledChannels' => OutreachChannelRegistry::enabledChannelKeys(),
            'notifications' => fn () => $this->cachedNotifications($user),
            'dailyEnrichmentQuota' => fn () => $this->cachedDailyQuota($user),
            'inboxUnreadCount' => fn () => $user
                ? app(InboxUnreadService::class)->unreadCountForUserCached($user->id)
                : 0,
        ];
    }

    /**
     * Set only on a customer's own domain; null means the platform's usual look.
     *
     * @return array<string, mixed>|null
     */
    /** Matches ResolveBrand: admin pages answer on the platform and on an admin's own domain. */
    private function adminPagesOpen(): bool
    {
        $brand = app(\App\V2\WhiteLabel\BrandContext::class)->current();

        return ! $brand || app(\App\V2\WhiteLabel\BrandResolver::class)->ownedByPlatformAdmin($brand);
    }

    private function brand(): ?array
    {
        $context = app(BrandContext::class);
        $brand = $context->current();

        return $brand ? [
            'logoUrl' => $brand->assetUrl('logo'),
            'supportEmail' => $brand->support_email,
            'poweredBy' => $brand->hide_powered_by ? null : $context->platformName(),
            'loginHeading' => $brand->login_heading,
            'loginText' => $brand->login_text,
        ] : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function cachedNotifications(?User $user): array
    {
        if (! $user || ! $user->current_organization_id) {
            return [];
        }

        $orgId = (int) $user->current_organization_id;

        return Cache::remember(
            "inertia:notifications:{$user->id}:{$orgId}",
            now()->addSeconds(20),
            function () use ($user, $orgId) {
                return V2UserActivity::query()
                    ->where('user_id', $user->id)
                    ->where('organization_id', $orgId)
                    ->latest()
                    ->limit(15)
                    ->get(['id', 'module', 'identifier', 'stat', 'meta', 'created_at'])
                    ->map(fn (V2UserActivity $row) => [
                        'id' => $row->id,
                        'module' => $row->module,
                        'identifier' => $row->identifier,
                        'stat' => $row->stat,
                        'meta' => is_array($row->meta) ? $row->meta : [],
                        'created_at' => $row->created_at?->toIso8601String(),
                    ])
                    ->values()
                    ->all();
            }
        );
    }

    private function cachedDailyQuota(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return Cache::remember(
            "inertia:enrichment-quota:{$user->id}",
            now()->addSeconds(15),
            fn () => app(DailyEnrichmentQuotaService::class)->payloadForUser($user)
        );
    }
}
