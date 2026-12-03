<?php

namespace App\Http\Controllers\Writer;

use App\Enums\TenantUserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Writer;
use App\Support\CentralAbility;
use App\Support\Impersonation;
use App\Support\TenantHome;
use App\Support\TenantImpersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Stancl\Tenancy\Middleware\ScopeSessions;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ImpersonationController extends Controller
{
    /**
     * Consumes a token issued on the central domain. The token is deleted before it is
     * trusted, so concurrent requests cannot both use it.
     */
    public function start(Request $request): RedirectResponse
    {
        abort_if(Impersonation::active($request) || TenantImpersonation::active($request), 403, 'Stop the current impersonation first.');

        $value = $request->input('token');

        abort_unless(is_string($value) && strlen($value) === 128, 403);

        $token = $this->consumeToken($value);

        abort_unless($token instanceof ImpersonationToken, 403);
        abort_unless((string) $token->tenant_id === (string) tenant()->getTenantKey(), 403);
        abort_unless($token->auth_guard === 'writer', 403);
        abort_if($token->created_at->lt(now()->subSeconds(Impersonation::ttl())) || $token->created_at->gt(now()), 403);

        $impersonator = User::query()->find($token->impersonator_id);
        $target = Writer::query()->find((int) $token->user_id);

        abort_if($target === null, 403);
        abort_unless(CentralAbility::canImpersonate($impersonator, $target), 403);

        $returnUrl = Impersonation::safeReturnUrl($token->return_url);

        abort_if($returnUrl === null, 403);

        Auth::guard('writer')->logout();
        $request->session()->invalidate();
        $request->session()->put(ScopeSessions::$tenantIdKey, tenant()->getTenantKey());
        Auth::guard('writer')->login($target);
        $request->session()->regenerate();

        $startedAt = now()->toIso8601String();
        $chainId = (string) Str::uuid();

        $request->session()->put(Impersonation::SESSION_KEY, [
            'impersonator_id' => $impersonator->getKey(),
            'impersonator_email' => $impersonator->email,
            'impersonator_name' => $impersonator->name,
            'impersonator_role' => $impersonator->role?->value,
            'writer_id' => $target->getKey(),
            'writer_name' => $target->name,
            'writer_email' => $target->email,
            'tenant_id' => (string) tenant()->getTenantKey(),
            'started_at' => $startedAt,
            'return_url' => $returnUrl,
            'chain_id' => $chainId,
            'level' => 1,
        ]);

        AuditLog::record('impersonation.started', $impersonator, (string) tenant()->getTenantKey(), [
            'level' => 1,
            'chain_id' => $chainId,
            'writer_id' => $target->getKey(),
            'writer_email' => $target->email,
            'writer_role' => $target->role?->value,
            'previous_identity' => $impersonator->email,
            'new_identity' => $target->email,
            'impersonator_role' => $impersonator->role?->value,
            'started_at' => $startedAt,
            'domain' => $request->getHost(),
        ]);

        return redirect(TenantHome::pathFor($target));
    }

    /**
     * Deletes the token inside a row lock before any of its claims are trusted.
     * An expired token is still removed so it cannot be replayed.
     */
    private function consumeToken(string $value): ImpersonationToken|false|null
    {
        $connection = (new ImpersonationToken)->getConnectionName();

        return DB::connection($connection)->transaction(function () use ($value) {
            $token = ImpersonationToken::query()->whereKey($value)->lockForUpdate()->first();

            if (! $token instanceof ImpersonationToken) {
                return null;
            }

            $expired = $token->created_at->lt(now()->subSeconds(Impersonation::ttl()))
                || $token->created_at->gt(now());

            $token->delete();

            return $expired ? false : $token;
        });
    }

    /**
     * Switches the tenant session to a writer while remembering the tenant admin
     * who started it. The admin's abilities are not kept on the session.
     */
    public function impersonate(Request $request, Writer $writer): RedirectResponse
    {
        $signedIn = $request->user('writer');
        $actor = $signedIn instanceof Writer ? TenantHome::fresh($signedIn) : null;
        $platform = Impersonation::details($request);

        abort_unless($actor instanceof Writer && $actor->isTenantAdmin(), 403);
        abort_if(TenantImpersonation::active($request), 403, 'Stop the current impersonation first.');
        abort_if($platform !== null && (! $actor->isOwner() || (int) $platform['writer_id'] !== (int) $actor->getKey()), 403);
        abort_if((int) $actor->getKey() === (int) $writer->getKey(), 403, 'You cannot impersonate yourself.');
        abort_if($writer->isOwner() || $writer->role !== TenantUserRole::Writer, 403, 'Only a tenant user can be impersonated.');

        $tenantId = (string) tenant()->getTenantKey();
        $chainId = is_string($platform['chain_id'] ?? null) ? $platform['chain_id'] : (string) Str::uuid();
        $central = $platform === null ? null : User::query()->find($platform['impersonator_id']);
        $startedAt = now()->toIso8601String();

        $this->switchWriter($request, $writer, $platform);
        TenantImpersonation::remember($request, $actor, $writer, $chainId);

        AuditLog::record('tenant_impersonation.started', $central, $tenantId, [
            'level' => 2,
            'chain_id' => $chainId,
            'actor_id' => (int) $actor->getKey(),
            'actor_email' => $actor->email,
            'previous_identity' => $actor->email,
            'new_identity' => $writer->email,
            'target_id' => (int) $writer->getKey(),
            'target_email' => $writer->email,
            'started_at' => $startedAt,
            'domain' => $request->getHost(),
        ]);

        return redirect()->route('tenant.app.dashboard');
    }

    public function stop(Request $request): SymfonyResponse|RedirectResponse
    {
        if (TenantImpersonation::active($request)) {
            return $this->stopTenantImpersonation($request);
        }

        $returnUrl = Impersonation::stop($request);

        abort_if($returnUrl === null, 403);

        Auth::guard('writer')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Inertia::location($returnUrl);
    }

    private function stopTenantImpersonation(Request $request): SymfonyResponse|RedirectResponse
    {
        $details = TenantImpersonation::details($request);
        $actor = TenantImpersonation::actor($request);
        $platform = Impersonation::details($request);

        abort_if($details === null, 403);
        abort_if($actor === null && $platform === null, 403);

        $central = $platform === null ? null : User::query()->find($platform['impersonator_id']);
        $returnUrl = $platform === null ? null : Impersonation::safeReturnUrl($platform['return_url'] ?? null);
        $canRestore = $actor instanceof Writer
            && $actor->isTenantAdmin()
            && ($platform === null || ($actor->isOwner() && (int) $platform['writer_id'] === (int) $actor->getKey()));

        AuditLog::record('tenant_impersonation.stopped', $central, $details['tenant_id'], [
            'level' => 2,
            'chain_id' => $details['chain_id'] ?? ($platform['chain_id'] ?? null),
            'actor_id' => $details['actor_id'],
            'actor_email' => $details['actor_email'],
            'previous_identity' => $details['writer_email'],
            'new_identity' => $canRestore ? $details['actor_email'] : ($platform['impersonator_email'] ?? null),
            'target_id' => $details['writer_id'],
            'target_email' => $details['writer_email'],
            'domain' => $request->getHost(),
            'started_at' => $details['started_at'],
            'ended_at' => now()->toIso8601String(),
            'duration_seconds' => max(0, now()->getTimestamp() - strtotime((string) $details['started_at'])),
        ]);

        if (! $canRestore && $platform !== null) {
            $returnUrl = Impersonation::stop($request);
        }

        Auth::guard('writer')->logout();
        $request->session()->invalidate();
        $request->session()->put(ScopeSessions::$tenantIdKey, tenant()->getTenantKey());

        if (! $canRestore) {
            $request->session()->regenerateToken();

            return $returnUrl === null
                ? redirect()->route('writer.login')
                : Inertia::location($returnUrl);
        }

        Auth::guard('writer')->login($actor);
        $request->session()->regenerate();

        if ($platform !== null) {
            $request->session()->put(Impersonation::SESSION_KEY, $platform);
        }

        return redirect()->route('tenant.admin.users.index');
    }

    /**
     * @param  array<string, mixed>|null  $platform
     */
    private function switchWriter(Request $request, Writer $target, ?array $platform): void
    {
        Auth::guard('writer')->logout();
        $request->session()->invalidate();
        $request->session()->put(ScopeSessions::$tenantIdKey, tenant()->getTenantKey());
        Auth::guard('writer')->login($target);
        $request->session()->regenerate();

        if ($platform !== null) {
            $request->session()->put(Impersonation::SESSION_KEY, $platform);
        }
    }
}
