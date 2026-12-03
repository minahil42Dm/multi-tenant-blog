<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use App\Models\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The tenant's default owner: the first admin created by provisioning. Its generated password
 * is hashed in the tenant database and kept encrypted centrally until the owner changes it.
 *
 * The tenant hash is the source of truth. The central copy is only ever returned after it has
 * been checked against that hash, so a copy that could not be cleared (central database down
 * when the owner changed their password, or a reset that failed half way) is never shown.
 */
final class TenantOwner
{
    public const PASSWORD_LENGTH = 24;

    public static function generatePassword(): string
    {
        return Str::password(self::PASSWORD_LENGTH);
    }

    public static function credential(Tenant $tenant): ?TenantOwnerCredential
    {
        return TenantOwnerCredential::query()->where('tenant_id', $tenant->getTenantKey())->first();
    }

    /**
     * Stores (or replaces) the encrypted credential. Called from central context only.
     */
    public static function storeCredential(Tenant $tenant, Writer $owner, #[SensitiveParameter] string $password): TenantOwnerCredential
    {
        $credential = self::credential($tenant) ?? new TenantOwnerCredential;
        $credential->forceFill([
            'tenant_id' => $tenant->getTenantKey(),
            'tenant_user_id' => (int) $owner->getKey(),
            'password' => $password,
        ])->save();

        return $credential;
    }

    /**
     * Checks the credential against the tenant: the recorded user must exist and still be
     * flagged as owner, and the stored password must still match their hash. Returns the
     * owner's email (null if the recorded user is no longer the owner) and the password
     * (null unless it is verified). A stored password that fails the check is cleared.
     *
     * Throws when the tenant database cannot be read, so nothing unverified is returned.
     *
     * @return array{email: ?string, password: ?string}
     */
    public static function verify(Tenant $tenant, TenantOwnerCredential $credential): array
    {
        $raw = $credential->getRawOriginal('password');
        $password = null;

        if ($raw !== null) {
            try {
                $password = $credential->password;
            } catch (DecryptException $exception) {
                report($exception);
                self::invalidate($credential, $raw, 'undecryptable');
                $raw = null;
            }
        }

        [$email, $reason] = $tenant->run(function () use ($credential, $password): array {
            $owner = Writer::query()->whereKey($credential->tenant_user_id)->first();

            if ($owner === null) {
                return [null, 'owner_missing'];
            }

            if (! $owner->isOwner()) {
                return [null, 'not_owner'];
            }

            if ($password !== null && ! Hash::check($password, (string) $owner->getAuthPassword())) {
                return [$owner->email, 'password_mismatch'];
            }

            return [$owner->email, null];
        });

        if ($raw !== null && $reason !== null) {
            self::invalidate($credential, $raw, $reason);
            $password = null;
        }

        return ['email' => $email, 'password' => $raw === null ? null : $password];
    }

    /**
     * Runs in tenant context once an owner's new password hash is committed. Clears only this
     * tenant's credential, and only when it belongs to the user whose password changed. A
     * failure here is reported, not thrown: the password change itself already succeeded, and
     * verify() refuses the stale copy because it no longer matches the hash.
     */
    public static function passwordChanged(Writer $owner): void
    {
        if (! tenancy()->initialized) {
            throw new RuntimeException('Owner password changes are tracked inside a tenant only.');
        }

        $tenantId = (string) tenant()->getTenantKey();

        try {
            $cleared = TenantOwnerCredential::query()
                ->where('tenant_id', $tenantId)
                ->where('tenant_user_id', (int) $owner->getKey())
                ->whereNotNull('password')
                ->update(['password' => null, 'updated_at' => now()]);

            AuditLog::record('tenant.owner_password_changed', null, $tenantId, [
                'tenant_user_id' => (int) $owner->getKey(),
                'credential_cleared' => $cleared > 0,
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Gives the tenant's recorded owner a new generated password: the hash goes to the tenant
     * database, the encrypted copy and the audit entry to the central database in one
     * transaction that also locks the credential row, so concurrent resets cannot interleave.
     * Returns false if the recorded user is missing or is no longer flagged as owner.
     *
     * If the central part fails after the tenant hash changed, the old copy no longer matches
     * the hash and verify() refuses it; the admin can simply reset again.
     */
    public static function resetPassword(Tenant $tenant, TenantOwnerCredential $credential, ?User $actor): bool
    {
        $connection = DB::connection($credential->getConnectionName());

        return $connection->transaction(function () use ($tenant, $credential, $actor): bool {
            $locked = TenantOwnerCredential::query()->whereKey($credential->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return false;
            }

            $password = self::generatePassword();

            $owner = $tenant->run(function () use ($locked, $password): ?Writer {
                $owner = Writer::query()->whereKey($locked->tenant_user_id)->first();

                if ($owner === null || ! $owner->isOwner()) {
                    return null;
                }

                $owner->forceFill(['password' => $password])->saveQuietly();

                return $owner;
            });

            if ($owner === null) {
                return false;
            }

            self::storeCredential($tenant, $owner, $password);
            unset($password);

            AuditLog::record('tenant.owner_password_reset', $actor, (string) $tenant->getTenantKey(), [
                'tenant_user_id' => (int) $owner->getKey(),
            ]);

            return true;
        });
    }

    /**
     * Clears a stored password that failed verification. Only clears the exact value that was
     * checked, so a fresh copy written by a concurrent reset is left alone. Failing to clear is
     * reported; the caller still treats the password as unavailable.
     */
    private static function invalidate(TenantOwnerCredential $credential, string $raw, string $reason): void
    {
        try {
            $cleared = TenantOwnerCredential::query()
                ->whereKey($credential->getKey())
                ->where('password', $raw)
                ->update(['password' => null, 'updated_at' => now()]);

            if ($cleared > 0) {
                AuditLog::record('tenant.owner_credentials_invalidated', null, $credential->tenant_id, [
                    'tenant_user_id' => $credential->tenant_user_id,
                    'reason' => $reason,
                ]);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
