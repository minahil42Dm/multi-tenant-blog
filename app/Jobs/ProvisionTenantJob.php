<?php

namespace App\Jobs;

use App\Enums\TenantUserRole;
use App\Exceptions\ProvisioningException;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use App\Models\Writer;
use App\Support\TenantId;
use App\Support\TenantOwner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SensitiveParameter;
use Stancl\Tenancy\Exceptions\TenantDatabaseAlreadyExistsException;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Stancl\Tenancy\Jobs\MigrateDatabase;
use Throwable;

/**
 * Creates the tenant database, migrates it, and creates the owner. The constructor
 * carries only the tenant id and the central actor id: the password is generated here.
 */
class ProvisionTenantJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public string $tenantId, public ?int $actorId = null)
    {
        $connection = config('queue.provisioning_connection');

        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }

        $this->onQueue((string) config('queue.provisioning_queue', 'tenant-provisioning'));
        $this->afterCommit = (bool) config('queue.provisioning_after_commit', true);
        $this->timeout = (int) config('queue.provisioning_timeout', 120);
    }

    public function tries(): int
    {
        return max(1, (int) config('queue.provisioning_tries', 3));
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        $backoff = config('queue.provisioning_backoff', [5, 15, 30]);

        return is_array($backoff) ? $backoff : [5, 15, 30];
    }

    public function handle(): void
    {
        $this->restoreCentralContext();

        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null || ! $tenant->isProvisioning()) {
            return;
        }

        $lock = Cache::lock('tenant-provisioning:'.$this->tenantId, $this->timeout + 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $tenant = $tenant->fresh();

            if ($tenant === null || ! $tenant->isProvisioning()) {
                return;
            }

            if (! $this->ensureDatabase($tenant)) {
                return;
            }

            $this->restoreCentralContext();
            app()->call([new MigrateDatabase($tenant->fresh()), 'handle']);
            $this->restoreCentralContext();

            $tenant = $tenant->fresh();

            if ($tenant->domains()->doesntExist()) {
                $this->giveUp(new ProvisioningException('The tenant has no domain, so setup cannot continue.'));

                return;
            }

            if (! $this->ensureOwner($tenant)) {
                return;
            }

            if (! $this->applyPendingLogo($tenant->fresh())) {
                return;
            }

            $tenant = $tenant->fresh();
            $email = $tenant->pending_owner_email;

            if (! $tenant->markProvisioned()) {
                return;
            }

            AuditLog::record('tenant.created', $this->actor(), $this->tenantId, [
                'name' => $tenant->name,
                'domains' => $tenant->domains()->orderBy('id')->pluck('domain')->all(),
                'primary_domain' => $tenant->primaryDomainName(),
                'admin_email' => $email,
            ]);

            $tenant->pending_owner_name = null;
            $tenant->pending_owner_email = null;
            $tenant->save();
        } finally {
            $lock->release();
            $this->restoreCentralContext();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->recordFailure($exception);
    }

    /**
     * A database this job created is claimed so a retry can migrate it and a delete can drop it.
     * A database that already existed is never claimed and never dropped.
     */
    private function ensureDatabase(Tenant $tenant): bool
    {
        $exists = TenantId::databaseExists($this->tenantId);

        if ($exists && ! $tenant->provisioning_owns_database) {
            $this->giveUp(new ProvisioningException('A database for this tenant already existed before provisioning. It was left untouched.'));

            return false;
        }

        if ($exists) {
            return true;
        }

        try {
            app()->call([new CreateDatabase($tenant), 'handle']);
        } catch (TenantDatabaseAlreadyExistsException) {
            $this->giveUp(new ProvisioningException('A database for this tenant already existed before provisioning. It was left untouched.'));

            return false;
        }

        $tenant->claimProvisionedDatabase();

        return true;
    }

    private function ensureOwner(Tenant $tenant): bool
    {
        $owner = $tenant->run(fn (): ?Writer => Writer::query()->where('is_owner', true)->first());
        $credential = TenantOwner::credential($tenant);

        if ($owner !== null && $credential?->hasPassword() === true) {
            return true;
        }

        $name = (string) $tenant->pending_owner_name;
        $email = (string) $tenant->pending_owner_email;

        if ($name === '' || $email === '') {
            $this->giveUp(new ProvisioningException('The first admin name and email were not saved with the tenant.'));

            return false;
        }

        if ($owner !== null) {
            $this->recoverOwnerCredential($tenant, $owner, $credential);

            return true;
        }

        $this->createOwner($tenant, $name, $email, TenantOwner::generatePassword());

        return true;
    }

    /**
     * The owner row exists but the encrypted copy does not. The original password cannot
     * be reconstructed, so this generates one replacement and then stops. A later retry
     * sees the stored copy and does not generate another.
     */
    private function recoverOwnerCredential(Tenant $tenant, Writer $owner, ?TenantOwnerCredential $credential): void
    {
        $credential ??= new TenantOwnerCredential;
        $credential->forceFill([
            'tenant_id' => $tenant->getTenantKey(),
            'tenant_user_id' => (int) $owner->getKey(),
            'password' => null,
        ])->save();

        if (! TenantOwner::resetPassword($tenant, $credential, $this->actor())) {
            throw new ProvisioningException('The first admin could not be recovered.');
        }
    }

    private function createOwner(Tenant $tenant, string $name, string $email, #[SensitiveParameter] string $password): void
    {
        try {
            $owner = $tenant->run(function () use ($name, $email, $password): Writer {
                $owner = new Writer;
                $owner->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'role' => TenantUserRole::Admin,
                    'is_owner' => true,
                ])->save();

                return $owner;
            });

            TenantOwner::storeCredential($tenant, $owner, $password);
        } finally {
            unset($password);
        }
    }

    private function applyPendingLogo(Tenant $tenant): bool
    {
        $pending = $tenant->pending_logo;

        if (! is_string($pending) || $pending === '') {
            return true;
        }

        $prefix = 'provisioning-logos/'.$tenant->getTenantKey().'/';

        if (! str_starts_with($pending, $prefix)) {
            $this->giveUp(new ProvisioningException('The staged logo could not be used.'));

            return false;
        }

        $extension = strtolower(pathinfo($pending, PATHINFO_EXTENSION));

        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) || ! Storage::disk('local')->exists($pending)) {
            $this->giveUp(new ProvisioningException('The staged logo could not be used.'));

            return false;
        }

        $contents = Storage::disk('local')->get($pending);

        $stored = $tenant->run(function () use ($contents, $extension): string {
            $path = 'branding/'.tenant()->getTenantKey().'/'.Str::random(40).'.'.$extension;
            Storage::disk('public')->put($path, $contents);

            return $path;
        });

        $tenant->logo = $stored;
        $tenant->pending_logo = null;
        $tenant->save();
        Storage::disk('local')->delete($pending);

        return true;
    }

    private function giveUp(ProvisioningException $exception): void
    {
        $this->recordFailure($exception);

        if ($this->job !== null) {
            $this->fail($exception);
        }
    }

    private function recordFailure(?Throwable $exception): void
    {
        $this->restoreCentralContext();

        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null || ! $tenant->isProvisioning()) {
            return;
        }

        $message = $exception instanceof ProvisioningException
            ? $exception->getMessage()
            : 'Tenant setup failed. Retry provisioning, or delete this tenant and start again.';

        if (! $tenant->markProvisioningFailed($message)) {
            return;
        }

        AuditLog::record('tenant.provisioning_failed', $this->actor(), $this->tenantId, [
            'reason' => $message,
        ]);

        if ($exception !== null && ! $exception instanceof ProvisioningException) {
            report($exception);
        }
    }

    private function actor(): ?User
    {
        return $this->actorId === null ? null : User::query()->find($this->actorId);
    }

    private function restoreCentralContext(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    }
}
