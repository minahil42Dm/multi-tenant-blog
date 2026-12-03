<?php

namespace App\Http\Middleware;

use App\Models\Writer;
use App\Support\TenantHome;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $writer = $request->user('writer');
        $writer = $writer instanceof Writer ? TenantHome::fresh($writer) : null;

        abort_unless($writer instanceof Writer && $writer->isTenantAdmin(), 403);

        return $next($request);
    }
}
