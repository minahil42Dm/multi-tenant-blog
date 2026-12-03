<?php

namespace Tests\Feature;

use App\Enums\TenantStatus;
use App\Enums\TenantUserRole;
use App\Jobs\ProvisionTenantJob;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use App\Models\Writer;
use App\Support\TenantLifecycle;
use App\Support\TenantOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class TenantProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['platform.domain' => 'platform.test']);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if (Schema::hasTable('tenants')) {
            Tenant::query()->get()->each(function (Tenant $tenant) {
                $id = (string) $tenant->getTenantKey();

                if ($tenant->provisioning_owns_database || $tenant->isActive() || $tenant->isSuspended()) {
                    $tenant->delete();
                } else {
                    TenantLifecycle::deleteWithoutDatabase($tenant);
                }

                File::delete(database_path('tenant'.$id));
                File::deleteDirectory(storage_path('tenant'.$id));
            });
        }

        parent::tearDown();
    }

    public function test_submitting_the_wizard_records_a_provisioning_tenant_and_does_not_build_its_database(): void
    {
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.tenants.store'), $this->payload())
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('success', 'Acme was submitted. Setup is running in the background.');

        $tenant = Tenant::query()->findOrFail('acme');
        $this->assertTrue($tenant->isProvisioning());
        $this->assertSame('Owner', $tenant->pending_owner_name);
        $this->assertSame('owner@acme.test', $tenant->pending_owner_email);
        $this->assertFalse($tenant->provisioning_owns_database);
        $this->assertSame(['acme.platform.test'], $tenant->domains()->pluck('domain')->all());
        $this->assertFileDoesNotExist(database_path('tenantacme'));
        $this->assertSame(0, TenantOwnerCredential::query()->count());
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.created')->exists());

        Queue::assertPushed(ProvisionTenantJob::class, function (ProvisionTenantJob $job) use ($admin) {
            $serialized = serialize($job);

            return $job->tenantId === 'acme'
                && $job->actorId === $admin->id
                && $job->queue === 'tenant-provisioning'
                && ! str_contains($serialized, 'owner@acme.test')
                && ! str_contains(strtolower($serialized), 'password');
        });
    }

    public function test_the_job_is_queued_only_after_the_creating_transaction_commits(): void
    {
        config([
            'queue.default' => 'database',
            'queue.provisioning_connection' => 'database',
            'queue.provisioning_after_commit' => true,
        ]);

        $queued = false;
        Event::listen(JobQueued::class, function () use (&$queued): void {
            $queued = true;
        });

        DB::beginTransaction();

        try {
            $tenant = TenantLifecycle::provision(
                ['id' => 'acme', 'name' => 'Acme'],
                ['acme.localhost'],
                ['name' => 'Owner', 'email' => 'owner@acme.test'],
            );

            $this->assertTrue($tenant->fresh()->isProvisioning());
            $this->assertFalse($queued);
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertFileDoesNotExist(database_path('tenantacme'));
        } finally {
            DB::rollBack();
        }

        $this->assertFalse($queued);
        $this->assertNull(Tenant::query()->find('acme'));
    }

    public function test_a_rolled_back_transaction_keeps_neither_the_tenant_nor_the_job(): void
    {
        config([
            'queue.default' => 'database',
            'queue.provisioning_connection' => 'database',
            'queue.provisioning_after_commit' => true,
        ]);

        try {
            DB::transaction(function () {
                TenantLifecycle::provision(
                    ['id' => 'acme', 'name' => 'Acme'],
                    ['acme.localhost'],
                    ['name' => 'Owner', 'email' => 'owner@acme.test'],
                );

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback', $exception->getMessage());
        }

        $this->assertNull(Tenant::query()->find('acme'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertFileDoesNotExist(database_path('tenantacme'));
    }

    public function test_the_job_provisions_the_database_owner_and_encrypted_credential(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $tenant = TenantLifecycle::provision(
            ['id' => 'acme', 'name' => 'Acme', 'brand_color' => '#112233'],
            ['acme.localhost'],
            ['name' => 'Owner', 'email' => 'owner@acme.test'],
            null,
            $admin,
        );

        $this->assertTrue($tenant->isActive());
        $this->assertTrue($tenant->provisioning_owns_database);
        $this->assertNull($tenant->pending_owner_email);
        $this->assertFileExists(database_path('tenantacme'));

        $credential = TenantOwner::credential($tenant);
        $password = $credential->password;

        $tenant->run(function () use ($password, $credential): void {
            $owner = Writer::query()->sole();
            $this->assertTrue($owner->isOwner());
            $this->assertSame(TenantUserRole::Admin, $owner->role);
            $this->assertSame($credential->tenant_user_id, $owner->id);
            $this->assertTrue(Hash::check($password, $owner->password));
            $this->assertNotSame($password, DB::table('users')->value('password'));
        });

        $this->assertNotSame($password, DB::table('tenant_owner_credentials')->value('password'));
        $this->assertSame($password, TenantOwner::verify($tenant, $credential)['password']);
        $this->assertSame($admin->id, AuditLog::query()->where('action', 'tenant.created')->sole()->actor_id);
        $this->assertFalse(tenancy()->initialized);
        $this->assertSame('#112233', $tenant->brand_color);
    }

    public function test_a_second_run_does_not_create_another_owner_or_credential(): void
    {
        $tenant = $this->provisioned();
        $ownerId = $tenant->run(fn () => Writer::query()->sole()->id);
        $credentialId = TenantOwner::credential($tenant)->id;
        $hash = $tenant->run(fn () => Writer::query()->sole()->password);

        DB::table('tenants')->where('id', 'acme')->update(['status' => TenantStatus::Provisioning->value]);

        (new ProvisionTenantJob('acme'))->handle();

        $this->assertTrue($tenant->fresh()->isActive());
        $tenant->run(fn () => $this->assertSame([$ownerId], Writer::query()->pluck('id')->all()));
        $tenant->run(fn () => $this->assertSame($hash, Writer::query()->sole()->password));
        $this->assertSame([$credentialId], TenantOwnerCredential::query()->pluck('id')->all());
    }

    public function test_failure_waits_until_the_attempts_are_exhausted(): void
    {
        config([
            'queue.default' => 'database',
            'queue.provisioning_connection' => 'database',
            'queue.provisioning_after_commit' => false,
            'queue.provisioning_backoff' => [0, 0, 0],
            'queue.provisioning_tries' => 3,
            'queue.provisioning_timeout' => 60,
        ]);

        Writer::creating(fn () => throw new RuntimeException('The password is Secret-Password-123'));

        TenantLifecycle::provision(
            ['id' => 'acme', 'name' => 'Acme'],
            ['acme.localhost'],
            ['name' => 'Owner', 'email' => 'owner@acme.test'],
        );

        $this->assertTrue(Tenant::query()->findOrFail('acme')->isProvisioning());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'tenant-provisioning')->count());

        $this->work();
        $this->assertTrue(Tenant::query()->findOrFail('acme')->isProvisioning());
        $this->work();
        $this->assertTrue(Tenant::query()->findOrFail('acme')->isProvisioning());
        $this->work();

        $tenant = Tenant::query()->findOrFail('acme');
        $this->assertTrue($tenant->isFailed());
        $this->assertNotNull($tenant->provisioning_failed_at);
        $this->assertStringNotContainsString('Secret-Password-123', (string) $tenant->provisioning_error);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'tenant-provisioning')->count());
        $this->assertSame(0, TenantOwnerCredential::query()->count());
        $this->assertTrue($tenant->provisioning_owns_database);
        $this->assertFileExists(database_path('tenantacme'));
    }

    public function test_only_a_super_admin_can_retry_a_failed_tenant_and_a_second_retry_is_refused(): void
    {
        $tenant = $this->failedTenant();

        config([
            'queue.default' => 'database',
            'queue.provisioning_connection' => 'database',
            'queue.provisioning_after_commit' => false,
        ]);

        $support = User::factory()->support()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($support)->post(route('admin.tenants.provisioning.retry', 'acme'))->assertForbidden();
        $this->actingAs($support)->delete(route('admin.tenants.destroy', 'acme'), [
            'confirm_domain' => 'acme.localhost',
        ])->assertForbidden();
        $this->assertTrue($tenant->fresh()->isFailed());

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.provisioning.retry', 'acme'))
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('success');

        $this->assertTrue($tenant->fresh()->isProvisioning());
        $this->assertNull($tenant->fresh()->provisioning_error);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'tenant-provisioning')->count());

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.provisioning.retry', 'acme'))
            ->assertSessionHas('error');

        $this->assertSame(1, DB::table('jobs')->where('queue', 'tenant-provisioning')->count());
        $this->assertSame($superAdmin->id, AuditLog::query()->where('action', 'tenant.provisioning_retried')->sole()->actor_id);
    }

    public function test_retrying_a_provisioned_owner_does_not_create_another_one(): void
    {
        $tenant = $this->provisioned();
        $hash = $tenant->run(fn () => Writer::query()->sole()->password);
        DB::table('tenants')->where('id', 'acme')->update([
            'status' => TenantStatus::Failed->value,
            'provisioning_error' => 'Earlier attempt failed.',
        ]);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.provisioning.retry', 'acme'))
            ->assertSessionHas('success');

        $this->assertTrue($tenant->fresh()->isActive());
        $tenant->run(function () use ($hash): void {
            $this->assertSame(1, Writer::query()->count());
            $this->assertSame($hash, Writer::query()->sole()->password);
        });
        $this->assertSame(1, TenantOwnerCredential::query()->count());
    }

    public function test_deleting_a_failed_tenant_does_not_drop_a_database_it_does_not_own(): void
    {
        File::put(database_path('tenantlegacy'), 'pre-existing');

        DB::table('tenants')->insert([
            'id' => 'legacy',
            'status' => TenantStatus::Provisioning->value,
            'provisioning_owns_database' => false,
            'data' => json_encode(['name' => 'Legacy', 'pending_owner_name' => 'Owner', 'pending_owner_email' => 'owner@legacy.test']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Tenant::query()->findOrFail('legacy')->domains()->create([
            'domain' => 'legacy.localhost',
            'is_primary' => true,
        ]);

        (new ProvisionTenantJob('legacy'))->handle();

        $legacy = Tenant::query()->findOrFail('legacy');
        $this->assertTrue($legacy->isFailed());
        $this->assertFalse($legacy->provisioning_owns_database);
        $this->assertSame('pre-existing', File::get(database_path('tenantlegacy')));

        $this->actingAs(User::factory()->superAdmin()->create())
            ->delete(route('admin.tenants.destroy', 'legacy'), ['confirm_domain' => 'legacy.localhost'])
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHas('success');

        $this->assertNull(Tenant::query()->find('legacy'));
        $this->assertSame('pre-existing', File::get(database_path('tenantlegacy')));
        $this->assertTrue(AuditLog::query()->where('action', 'tenant.deleted')->where('tenant_id', 'legacy')->sole()->metadata['database_preserved']);

        File::delete(database_path('tenantlegacy'));
    }

    public function test_an_active_tenant_cannot_be_deleted_through_the_provisioning_cleanup(): void
    {
        $this->provisioned();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->delete(route('admin.tenants.destroy', 'acme'), ['confirm_domain' => 'acme.localhost'])
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('error');

        $this->assertTrue(Tenant::query()->findOrFail('acme')->isActive());
        $this->assertFileExists(database_path('tenantacme'));
    }

    public function test_the_job_restores_the_central_context_when_a_step_throws(): void
    {
        Queue::fake();
        TenantLifecycle::provision(
            ['id' => 'acme', 'name' => 'Acme'],
            ['acme.localhost'],
            ['name' => 'Owner', 'email' => 'owner@acme.test'],
        );

        Writer::creating(fn () => throw new RuntimeException('Tenant database rejected the admin.'));

        try {
            (new ProvisionTenantJob('acme'))->handle();
            $this->fail('The provisioning job should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertFalse(tenancy()->initialized);
        $this->assertSame(config('tenancy.database.central_connection'), DB::getDefaultConnection());
        $this->assertTrue(Tenant::query()->findOrFail('acme')->isProvisioning());
    }

    public function test_creating_a_tenant_directly_stays_synchronous_and_active(): void
    {
        Queue::fake();

        $tenant = Tenant::create(['id' => 'old', 'name' => 'Old']);

        $this->assertSame(TenantStatus::Active, $tenant->fresh()->status);
        $this->assertFalse($tenant->provisioning_owns_database);
        $this->assertFileExists(database_path('tenantold'));
        Queue::assertNothingPushed();
    }

    public function test_retry_is_rejected_for_active_and_suspended_tenants(): void
    {
        $tenant = $this->provisioned();
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->from(route('admin.tenants.show', 'acme'))
            ->post(route('admin.tenants.provisioning.retry', 'acme'))
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('error', 'Acme is not waiting to be retried.');

        $this->assertTrue($tenant->fresh()->isActive());
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.provisioning_retried')->exists());

        $this->assertTrue($tenant->fresh()->suspend());

        $this->actingAs($admin)
            ->from(route('admin.tenants.show', 'acme'))
            ->post(route('admin.tenants.provisioning.retry', 'acme'))
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('error', 'Acme is not waiting to be retried.');

        $this->assertTrue($tenant->fresh()->isSuspended());
        $this->assertSame(1, $tenant->run(fn () => Writer::query()->count()));
        $this->assertSame(1, TenantOwnerCredential::query()->count());
    }

    public function test_deleting_a_failed_tenant_drops_only_the_database_its_provisioning_owns(): void
    {
        $tenant = $this->provisioned();
        $other = database_path('tenantother');
        File::put($other, 'leave-me');

        DB::table('tenants')->where('id', 'acme')->update([
            'status' => TenantStatus::Failed->value,
            'provisioning_error' => 'Setup failed.',
        ]);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->delete(route('admin.tenants.destroy', 'acme'), ['confirm_domain' => 'acme.localhost'])
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHas('success');

        $this->assertNull(Tenant::query()->find('acme'));
        $this->assertFileDoesNotExist(database_path('tenantacme'));
        $this->assertSame('leave-me', File::get($other));
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.deleted')->where('tenant_id', 'acme')->sole()->metadata['database_preserved']);

        File::delete($other);
        unset($tenant);
    }

    public function test_a_tenant_cannot_be_deleted_while_its_provisioning_lock_is_held(): void
    {
        $tenant = $this->provisioned();
        DB::table('tenants')->where('id', 'acme')->update(['status' => TenantStatus::Provisioning->value]);

        $lock = Cache::lock('tenant-provisioning:acme', 30);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs(User::factory()->superAdmin()->create())
                ->delete(route('admin.tenants.destroy', 'acme'), ['confirm_domain' => 'acme.localhost'])
                ->assertRedirect(route('admin.tenants.show', 'acme'))
                ->assertSessionHas('error', 'Acme is still being provisioned. Try deleting it again once that finishes.');

            $this->assertTrue($tenant->fresh()->isProvisioning());
            $this->assertFileExists(database_path('tenantacme'));
            $this->assertFalse(AuditLog::query()->where('action', 'tenant.deleted')->exists());
        } finally {
            $lock->release();
        }
    }

    public function test_the_provisioning_page_hides_credentials_and_shows_the_failure_state(): void
    {
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->post(route('admin.tenants.store'), $this->payload());

        $this->actingAs($admin)
            ->get(route('admin.tenants.show', 'acme'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tenant.status', 'provisioning')
                ->where('tenant.is_provisioning', true)
                ->where('ownerCredentials', null)
                ->missing('tenant.pending_owner_email'));

        DB::table('tenants')->where('id', 'acme')->update([
            'status' => TenantStatus::Failed->value,
            'provisioning_error' => 'Tenant setup failed. Retry provisioning, or delete this tenant and start again.',
            'provisioning_failed_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.tenants.show', 'acme'))
            ->assertOk()
            ->assertDontSee('owner@acme.test', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('tenant.is_failed', true)
                ->where('tenant.is_provisioning', false)
                ->where('tenant.provisioning_error', 'Tenant setup failed. Retry provisioning, or delete this tenant and start again.')
                ->where('ownerCredentials', null));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Acme',
            'tenant_id' => 'acme',
            'subdomain' => 'acme',
            'primary_domain' => 'subdomain',
            'admin_name' => 'Owner',
            'admin_email' => 'owner@acme.test',
            ...$overrides,
        ];
    }

    private function provisioned(): Tenant
    {
        return TenantLifecycle::provision(
            ['id' => 'acme', 'name' => 'Acme'],
            ['acme.localhost'],
            ['name' => 'Owner', 'email' => 'owner@acme.test'],
        );
    }

    private function failedTenant(): Tenant
    {
        $tenant = $this->provisioned();
        DB::table('tenants')->where('id', 'acme')->update([
            'status' => TenantStatus::Failed->value,
            'provisioning_error' => 'Earlier attempt failed.',
            'provisioning_failed_at' => now(),
        ]);

        return $tenant->fresh();
    }

    private function work(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'tenant-provisioning',
            '--once' => true,
        ]);
    }
}
