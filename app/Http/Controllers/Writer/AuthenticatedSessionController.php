<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Writer\LoginRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Writer;
use App\Support\Impersonation;
use App\Support\TenantHome;
use App\Support\TenantImpersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Writer/Auth/Login', [
            'status' => session('status'),
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $writer = $request->user('writer');

        return $writer instanceof Writer
            ? TenantHome::afterLogin($writer)
            : redirect()->route('writer.login');
    }

    public function destroy(Request $request): SymfonyResponse
    {
        $this->closeTenantImpersonation($request);

        $impersonationReturnUrl = Impersonation::stop($request);

        Auth::guard('writer')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return $impersonationReturnUrl
            ? Inertia::location($impersonationReturnUrl)
            : redirect()->route('writer.login');
    }

    /**
     * Logout ends every hop. Record the tenant-user hop before the session is destroyed
     * so a level-2 logout is not left as an open impersonation.
     */
    private function closeTenantImpersonation(Request $request): void
    {
        $details = TenantImpersonation::details($request);

        if ($details === null) {
            return;
        }

        $platform = Impersonation::details($request);
        $central = $platform === null ? null : User::query()->find($platform['impersonator_id']);

        AuditLog::record('tenant_impersonation.stopped', $central, $details['tenant_id'], [
            'level' => 2,
            'chain_id' => $details['chain_id'] ?? ($platform['chain_id'] ?? null),
            'actor_id' => $details['actor_id'],
            'actor_email' => $details['actor_email'],
            'previous_identity' => $details['writer_email'],
            'new_identity' => $platform['impersonator_email'] ?? null,
            'target_id' => $details['writer_id'],
            'target_email' => $details['writer_email'],
            'domain' => $request->getHost(),
            'started_at' => $details['started_at'],
            'ended_at' => now()->toIso8601String(),
            'duration_seconds' => max(0, now()->getTimestamp() - strtotime((string) $details['started_at'])),
        ]);
    }
}
