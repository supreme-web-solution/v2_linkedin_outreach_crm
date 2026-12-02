<?php

namespace App\Http\Middleware;

use App\Models\V2Organization;
use App\V2\Services\UserBootstrapService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every signed-in person gets a workspace, whichever way their account was made
 * (sign-up form, seeder, console, an older account). The browser extension is not needed.
 */
class EnsureWorkspace
{
    public function __construct(private readonly UserBootstrapService $bootstrap) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user && ! $this->hasWorkspace($user->current_organization_id)) {
            try {
                $this->bootstrap->ensurePersonalOrganization($user);
            } catch (\Throwable $e) {
                // Two page loads at once can race to create it: the next request finds it.
                report($e);
            }
        }

        return $next($request);
    }

    private function hasWorkspace(mixed $organizationId): bool
    {
        return $organizationId && V2Organization::query()->whereKey($organizationId)->exists();
    }
}
