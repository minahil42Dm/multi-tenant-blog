<?php

namespace App\Http\Middleware;

use App\Models\Writer;
use App\Support\TenantHome;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The tenant user area. Tenant admins are refused here so the two areas stay separate.
 */
class EnsureTenantUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $writer = $request->user('writer');
        $writer = $writer instanceof Writer ? TenantHome::fresh($writer) : null;

        abort_unless($writer instanceof Writer && ! $writer->isTenantAdmin(), 403);

        return $next($request);
    }
}
