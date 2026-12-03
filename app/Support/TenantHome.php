<?php

namespace App\Support;

use App\Models\Writer;
use Illuminate\Http\RedirectResponse;

/**
 * The signed-in tenant user's home area. Admins use /admin. Everyone else uses /app.
 * The role comes from the tenant user record, never from the request.
 */
final class TenantHome
{
    public static function areaFor(?Writer $writer): string
    {
        return $writer instanceof Writer && $writer->isTenantAdmin()
            ? 'tenant.admin'
            : 'tenant.app';
    }

    public static function nameFor(?Writer $writer): string
    {
        return self::areaFor($writer).'.dashboard';
    }

    public static function pathFor(?Writer $writer): string
    {
        return $writer instanceof Writer && $writer->isTenantAdmin() ? '/admin' : '/app';
    }

    public static function route(string $name, mixed $parameters = [], ?Writer $writer = null): string
    {
        $writer ??= auth('writer')->user();

        return route(self::areaFor($writer instanceof Writer ? $writer : null).'.'.$name, $parameters);
    }

    /**
     * The tenant user row as stored now. The in-memory model is not trusted for
     * role decisions: its role can be stale or changed during the request.
     */
    public static function fresh(?Writer $writer): ?Writer
    {
        if (! $writer instanceof Writer || ! tenancy()->initialized) {
            return null;
        }

        $fresh = Writer::query()
            ->whereKey($writer->getKey())
            ->where('email', $writer->email)
            ->first();

        return $fresh instanceof Writer ? $fresh : null;
    }

    public static function afterLogin(Writer $writer): RedirectResponse
    {
        $writer = self::fresh($writer) ?? $writer;
        $prefix = self::pathFor($writer);
        $path = self::safeIntendedPath($prefix);

        if ($path !== null) {
            return redirect()->to($path);
        }

        return redirect()->route(self::nameFor($writer));
    }

    /**
     * A same-host path inside this user's area. The original URL is never reused,
     * so a forged host or the other role's prefix cannot become the destination.
     */
    private static function safeIntendedPath(string $prefix): ?string
    {
        $intended = session()->pull('url.intended');

        if (! is_string($intended) || $intended === '') {
            return null;
        }

        $parts = parse_url($intended);

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if ($path !== $prefix && ! str_starts_with($path, $prefix.'/')) {
            return null;
        }

        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        if (isset($parts['host']) && strtolower((string) $parts['host']) !== strtolower(request()->getHost())) {
            return null;
        }

        if (isset($parts['scheme']) && ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $path.$query;
    }
}
