<?php

namespace App\Http\Middleware;

use App\Models\Writer;
use App\Support\CentralAbility;
use App\Support\Impersonation;
use App\Support\TenantAbility;
use App\Support\TenantBranding;
use App\Support\TenantHome;
use App\Support\TenantImpersonation;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => tenancy()->initialized
                    ? self::tenantUser($request)
                    : $request->user(),
                'can' => fn () => tenancy()->initialized
                    ? TenantAbility::for($request->user('writer'))
                    : CentralAbility::for($request->user('web')),
                'area' => function () use ($request) {
                    if (! tenancy()->initialized) {
                        return null;
                    }

                    return TenantHome::areaFor(self::tenantUser($request));
                },
            ],
            'tenant' => fn () => tenancy()->initialized ? [
                'name' => tenant('name'),
            ] : null,
            'branding' => fn () => tenancy()->initialized ? TenantBranding::current() : null,
            'impersonation' => function () use ($request) {
                $platform = Impersonation::details($request);
                $tenantLevel = TenantImpersonation::details($request);

                if ($platform === null && $tenantLevel === null) {
                    return null;
                }

                $chain = [];

                if ($platform !== null) {
                    $chain[] = [
                        'name' => $platform['impersonator_name'] ?? $platform['impersonator_email'],
                        'email' => $platform['impersonator_email'],
                        'label' => 'central',
                    ];
                    $chain[] = [
                        'name' => $platform['writer_name'],
                        'email' => $platform['writer_email'],
                        'label' => 'admin',
                    ];
                }

                if ($tenantLevel !== null) {
                    if ($platform === null) {
                        $chain[] = [
                            'name' => $tenantLevel['actor_name'],
                            'email' => $tenantLevel['actor_email'],
                            'label' => 'admin',
                        ];
                    }

                    $chain[] = [
                        'name' => $tenantLevel['writer_name'],
                        'email' => $tenantLevel['writer_email'],
                        'label' => 'user',
                    ];
                }

                $current = $tenantLevel ?? $platform;

                return [
                    'level' => $tenantLevel !== null ? 'tenant' : 'platform',
                    'depth' => $platform !== null && $tenantLevel !== null ? 2 : 1,
                    'chain' => $chain,
                    'writer_name' => $current['writer_name'],
                    'writer_email' => $current['writer_email'],
                    'impersonator_name' => $tenantLevel !== null
                        ? $tenantLevel['actor_name']
                        : ($platform['impersonator_name'] ?? $platform['impersonator_email']),
                    'impersonator_email' => $tenantLevel !== null
                        ? $tenantLevel['actor_email']
                        : $platform['impersonator_email'],
                    'impersonator_label' => $tenantLevel !== null ? 'tenant admin' : 'platform administrator',
                    'tenant_name' => (string) tenant('name'),
                ];
            },
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }

    private static function tenantUser(Request $request): ?Writer
    {
        $writer = $request->user('writer');

        return $writer instanceof Writer ? TenantHome::fresh($writer) : null;
    }
}
