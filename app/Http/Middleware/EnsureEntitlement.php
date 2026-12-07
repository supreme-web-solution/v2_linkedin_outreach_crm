<?php

namespace App\Http\Middleware;

use App\V2\Services\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEntitlement
{
    public function __construct(private readonly EntitlementService $entitlements)
    {
    }

    public function handle(Request $request, Closure $next, string $entitlement = 'FE'): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if ($entitlement === 'AiCalling') {
            if (! $this->entitlements->canAccessAiCalling($user)) {
                return redirect()->route('dashboard')->with('error', 'AI Calling is an add-on. Ask your admin to enable it for your account.');
            }
        } elseif ($entitlement === 'WhiteLabel') {
            // No Bundle fallback: only the account's own switch counts.
            abort_unless($this->entitlements->canWhiteLabel($user), 403);
        } elseif (array_key_exists($entitlement, config('billing.upgrade_pages', []))) {
            // Sold on its own: the older Bundle does not include it.
            abort_unless($this->entitlements->has($user, $entitlement), 403);
        } elseif ($entitlement === 'FE') {
            if (! $this->entitlements->canAccessCrm($user)) {
                return redirect()->route('license.fe')->with('error', 'Purchase FE access or activate your license to use the CRM.');
            }
        } elseif (! $this->entitlements->hasAny($user, $this->expandEntitlement($entitlement))) {
            abort(403, 'This feature requires an upgraded license.');
        }

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private function expandEntitlement(string $entitlement): array
    {
        return array_values(array_unique([$entitlement, 'Bundle']));
    }
}
