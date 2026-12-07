<?php

namespace App\Http\Middleware;

use App\V2\WhiteLabel\BrandContext;
use App\V2\WhiteLabel\BrandResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Runs on every request, before the session starts: a verified customer domain loads that brand. */
class ResolveBrand
{
    /** Platform-only: these never answer on a customer's domain. */
    private const PLATFORM_ONLY = [
        'api/*', 'webhooks/*', 'unipile/*',
        'create-reseller', 'auth/fe', 'auth/bundle-access', 'auth/reseller-access',
    ];

    /** Closed too, unless the domain belongs to a platform admin. */
    private const ADMIN_ONLY = ['admin/*', 'horizon*'];

    public function __construct(
        private readonly BrandResolver $resolver,
        private readonly BrandContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();
        $host = strtolower($request->getHost());

        if ($this->resolver->isPlatformHost($host)) {
            return $next($request);
        }

        try {
            $brand = $this->resolver->forHost($host);
        } catch (Throwable $exception) {
            // For example before the migration has run: carry on as the platform.
            report($exception);

            return $next($request);
        }

        if (! $brand) {
            abort_if($this->strict() && ! $request->is('up'), 404);
            $request->attributes->set('unknownHost', true);

            return $next($request);
        }

        abort_if($request->is(...self::PLATFORM_ONLY), 404);
        abort_if($request->is(...self::ADMIN_ONLY) && ! $this->resolver->ownedByPlatformAdmin($brand), 404);

        $this->context->apply($brand);
        // The stored domain, not the request header, is what links are built from.
        URL::forceRootUrl($brand->url());

        return $next($request);
    }

    private function strict(): bool
    {
        $setting = config('whitelabel.strict_hosts');

        if ($setting !== null && $setting !== '') {
            return filter_var($setting, FILTER_VALIDATE_BOOLEAN);
        }

        return app()->isProduction() && filled(config('whitelabel.cname_target'));
    }
}
