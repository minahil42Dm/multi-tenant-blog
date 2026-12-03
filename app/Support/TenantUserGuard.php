<?php

namespace App\Support;

use App\Enums\TenantUserRole;
use App\Models\Writer;

/**
 * Limits that keep a tenant from losing its owner, its last admin, or the signed-in admin's own account.
 */
final class TenantUserGuard
{
    public const OWNER_DEMOTION_MESSAGE = 'The tenant owner cannot be demoted.';

    public const OWNER_DELETION_MESSAGE = 'The tenant owner cannot be deleted.';

    public const OWNER_CREDENTIALS_MESSAGE = 'Only the tenant owner can change the owner\'s email or password.';

    public static function demotionBlocked(Writer $actor, Writer $target, TenantUserRole $role): ?string
    {
        if (! $target->isTenantAdmin() || $role === TenantUserRole::Admin) {
            return null;
        }

        if ($target->isOwner()) {
            return self::OWNER_DEMOTION_MESSAGE;
        }

        if (self::lockedAdminCount() <= 1) {
            return 'The last tenant admin cannot be demoted.';
        }

        if ((int) $actor->getKey() === (int) $target->getKey()) {
            return 'You cannot change your own role.';
        }

        return null;
    }

    public static function deletionBlocked(Writer $actor, Writer $target): ?string
    {
        if ($target->isOwner()) {
            return self::OWNER_DELETION_MESSAGE;
        }

        if ($target->isTenantAdmin() && self::lockedAdminCount() <= 1) {
            return 'The last tenant admin cannot be deleted.';
        }

        if ((int) $actor->getKey() === (int) $target->getKey()) {
            return 'You cannot delete your own account.';
        }

        return null;
    }

    /**
     * Another admin taking over the owner's email or password would take over the tenant;
     * a forgotten owner password is reset by a super admin instead.
     */
    public static function ownerCredentialChangeBlocked(Writer $actor, Writer $target): ?string
    {
        if (! $target->isOwner() || (int) $actor->getKey() === (int) $target->getKey()) {
            return null;
        }

        return $target->isDirty(['email', 'password']) ? self::OWNER_CREDENTIALS_MESSAGE : null;
    }

    public static function adminCount(): int
    {
        return Writer::query()->where('role', TenantUserRole::Admin)->count();
    }

    /**
     * Locks every tenant-admin row for the surrounding transaction so two
     * requests cannot both observe more than one admin and then remove one.
     */
    public static function lockedAdminCount(): int
    {
        return Writer::query()
            ->where('role', TenantUserRole::Admin)
            ->orderBy('id')
            ->lockForUpdate()
            ->count();
    }
}
