<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Support\TenantOwner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Super-admin access to a tenant owner's generated password. The password is never part of
 * page props: it is returned only by reveal(), which is audited on every success.
 */
class TenantOwnerCredentialController extends Controller
{
    public function reveal(Request $request, string $centralDomain, Tenant $tenant): JsonResponse
    {
        abort_unless($tenant->isActive(), 403, 'Credentials are only available for active tenants.');

        $credential = TenantOwner::credential($tenant);

        abort_if($credential === null || ! $credential->hasPassword(), 404, 'Credentials no longer available.');

        try {
            $password = TenantOwner::verify($tenant, $credential)['password'];
        } catch (Throwable $exception) {
            report($exception);

            abort(503, 'The credentials could not be verified. Please try again.');
        }

        abort_if($password === null, 404, 'Credentials no longer available.');

        AuditLog::record('tenant.owner_credentials_revealed', $request->user(), (string) $tenant->getTenantKey(), [
            'tenant_user_id' => $credential->tenant_user_id,
        ]);

        return response()
            ->json(['password' => $password])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function reset(Request $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        abort_unless($tenant->isActive(), 403, 'Credentials are only available for active tenants.');

        $credential = TenantOwner::credential($tenant);

        abort_if($credential === null, 404, 'This tenant has no default owner.');

        try {
            $reset = TenantOwner::resetPassword($tenant, $credential, $request->user());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', 'The password could not be reset. Please try again.');
        }

        if (! $reset) {
            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', 'The recorded owner no longer exists in this tenant or is no longer its owner, so no password was reset.');
        }

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with('success', 'A new password was generated for the tenant owner. Reveal it in the first admin credentials card.');
    }
}
