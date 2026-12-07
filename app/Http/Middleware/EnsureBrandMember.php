<?php

namespace App\Http\Middleware;

use App\V2\WhiteLabel\BrandContext;
use App\V2\WhiteLabel\BrandResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a customer domain to its own people, however they signed in (password, passkey,
 * remembered cookie), and keeps open sign-up off it.
 */
class EnsureBrandMember
{
    public function __construct(
        private readonly BrandContext $context,
        private readonly BrandResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $brand = $this->context->current();

        if (! $brand) {
            return $next($request);
        }

        $user = Auth::user();

        if ($user && ! $this->resolver->isMember($brand, $user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('status', 'That account does not have access here.');
        }

        // Only invited teammates create accounts on a customer domain.
        if (! $user && $request->isMethod('GET') && $request->is('register')
            && ! str_contains((string) $request->session()->get('url.intended'), '/team/accept/')) {
            abort(404);
        }

        return $next($request);
    }
}
