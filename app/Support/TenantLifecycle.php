<?php

namespace App\Support;

use App\Enums\TenantStatus;
use App\Exceptions\TenantDeletionException;
use App\Jobs\ProvisionTenantJob;
use App\Models\Domain;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Throwable;

/**
 * Creating and deleting tenants. Both rely on stancl's TenantCreated / TenantDeleted
 * pipelines for the tenant database, so no database is ever created or dropped by hand.
 */
final class TenantLifecycle
{
    private const LOGO_PATTERN = '/^tenant-logos\/[A-Za-z0-9][A-Za-z0-9._-]*$/';

    /**
     * While true, the TenantCreated pipeline does not create a database. Provisioning
     * does that later, inside ProvisionTenantJob. Tenant::create() leaves this false.
     */
    private static bool $deferPipeline = false;

    public static function pipelineDeferred(): bool
    {
        return self::$deferPipeline;
    }

    /**
     * Saves the central tenant, its domains and its branding, then dispatches provisioning.
     * The tenant database, migrations, owner and password are created by ProvisionTenantJob,
     * which generates the password itself so a queued payload never contains it.
     *
     * The central row is saved without the TenantCreated pipeline. That pipeline stays in
     * place for Tenant::create(), which existing tenants and seeders still use synchronously.
     * Passing an `id` uses it as the tenant ID; otherwise stancl's generator supplies one.
     *
     * @param  array{id?: string, name: string, app_name?: string, brand_color?: string, accent_color?: string}  $attributes
     * @param  array<int, string>  $domains
     * @param  array{name: string, email: string}  $admin
     *
     * @throws Throwable
     */
    public static function provision(array $attributes, array $domains, array $admin, ?UploadedFile $logo = null, ?User $actor = null): Tenant
    {
        $stagedLogo = null;

        try {
            $tenant = DB::transaction(function () use ($attributes, $domains, $admin, $logo, &$stagedLogo): Tenant {
                $tenant = new Tenant($attributes);

                if ($tenant->getKey() !== null && TenantId::databaseExists((string) $tenant->getKey())) {
                    throw new RuntimeException('A database for tenant ID "'.$tenant->getKey().'" already exists.');
                }

                $tenant->forceFill([
                    'status' => TenantStatus::Provisioning,
                    'pending_owner_name' => $admin['name'],
                    'pending_owner_email' => $admin['email'],
                ]);

                self::$deferPipeline = true;

                try {
                    $tenant->save();
                } finally {
                    self::$deferPipeline = false;
                }

                foreach (array_values($domains) as $index => $domain) {
                    $tenant->domains()->create([
                        'domain' => $domain,
                        'is_primary' => $index === 0,
                    ]);
                }

                if ($logo !== null) {
                    $extension = strtolower((string) $logo->guessExtension());
                    $extension = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) ? $extension : 'png';
                    $stagedLogo = $logo->storeAs(
                        'provisioning-logos/'.$tenant->getKey(),
                        (string) Str::uuid().'.'.$extension,
                        'local',
                    );

                    if (! is_string($stagedLogo)) {
                        throw new RuntimeException('The logo could not be stored for provisioning.');
                    }

                    $tenant->pending_logo = $stagedLogo;
                    $tenant->save();
                }

                return $tenant;
            });
        } catch (Throwable $exception) {
            if (is_string($stagedLogo)) {
                Storage::disk('local')->delete($stagedLogo);
            }

            throw $exception;
        }

        self::dispatchProvisioning($tenant, $actor);

        return $tenant->fresh() ?? $tenant;
    }

    public static function dispatchProvisioning(Tenant $tenant, ?User $actor): void
    {
        ProvisionTenantJob::dispatch((string) $tenant->getTenantKey(), $actor?->getKey());
    }

    /**
     * Removes a provisioning or failed tenant without dropping a database this attempt
     * does not own. The caller has already checked provisioning_owns_database.
     */
    public static function deleteWithoutDatabase(Tenant $tenant): void
    {
        if ($tenant->provisioning_owns_database) {
            throw new RuntimeException('This tenant database is owned by provisioning and cannot be abandoned.');
        }

        $tenantId = (string) $tenant->getTenantKey();
        $databaseExists = TenantId::databaseExists($tenantId);

        $tenant->domains()->get()->each->delete();
        ImpersonationToken::query()->where('tenant_id', $tenantId)->delete();
        TenantOwnerCredential::query()->where('tenant_id', $tenantId)->delete();
        Tenant::withoutEvents(fn () => $tenant->delete());

        if (is_string($tenant->pending_logo)) {
            Storage::disk('local')->delete($tenant->pending_logo);
        }

        if (! $databaseExists) {
            self::deleteTenantStorage($tenantId);
        }
    }

    /**
     * Deletes a tenant through stancl's pipeline, then removes its central files.
     *
     * @throws TenantDeletionException
     */
    public static function delete(Tenant $tenant): void
    {
        $tenantId = (string) $tenant->getTenantKey();
        $logo = $tenant->logo;
        $databaseName = $tenant->database()->getName();

        try {
            $tenant->run(function (): void {
                HomepageCache::forget();
                TenantBranding::forget();
            });
        } catch (Throwable $exception) {
            report($exception);
        }

        ImpersonationToken::query()->where('tenant_id', $tenantId)->delete();

        try {
            $tenant->delete();
        } catch (Throwable $exception) {
            throw new TenantDeletionException(
                Tenant::query()->whereKey($tenantId)->exists(),
                $databaseName,
                $exception,
            );
        }

        Domain::query()->where('tenant_id', $tenantId)->delete();
        TenantOwnerCredential::query()->where('tenant_id', $tenantId)->delete();

        self::deleteLogo(is_string($logo) ? $logo : null);
        self::deleteTenantStorage($tenantId);
    }

    public static function isManagedLogo(?string $path): bool
    {
        return is_string($path) && preg_match(self::LOGO_PATTERN, $path) === 1;
    }

    public static function deleteLogo(?string $path): void
    {
        if (self::isManagedLogo($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    private static function deleteTenantStorage(string $tenantId): void
    {
        if (tenancy()->initialized || preg_match('/^[A-Za-z0-9-]+$/', $tenantId) !== 1) {
            return;
        }

        $directory = storage_path(config('tenancy.filesystem.suffix_base').$tenantId);

        if (File::isDirectory($directory)) {
            File::deleteDirectory($directory);
        }
    }
}
