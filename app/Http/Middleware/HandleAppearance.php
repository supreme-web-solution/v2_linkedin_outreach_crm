<?php

namespace App\Http\Middleware;

use App\V2\WhiteLabel\BrandContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $brand = app(BrandContext::class)->current();
        $appearance = $request->cookie('appearance') ?? $brand?->appearance ?? 'system';

        // Printed into a script tag, so only the known values pass.
        View::share('appearance', in_array($appearance, ['light', 'dark', 'system'], true) ? $appearance : 'system');
        View::share('brand', $brand);

        return $next($request);
    }
}
