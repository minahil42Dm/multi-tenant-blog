<?php

namespace Tests\Feature;

use App\Enums\TenantStatus;
use App\Enums\TenantUserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Writer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Tests\TestCase;

class ImpersonationHierarchyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if (Schema::hasTable('tenants')) {
            Tenant::query()->get()->each(fn (Tenant $tenant) => $tenant->delete());
        }

        parent::tearDown();
    }

    public function test_a_third_impersonation_level_is_rejected(): void
    {
        [$tenant, $owner, $jane, $central] = $this->chain();
        $bob = $this->writer($tenant, 'bob@alpha.test', 'Bob');

        $this->post('http://alpha.localhost/admin/users/'.$bob->id.'/impersonate')
            ->assertForbidden();

        $this->assertAuthenticatedAs($jane, 'writer');
        $this->get('http://alpha.localhost/app')->assertOk();
        $this->get('http://alpha.localhost/admin')->assertForbidden();
        $started = AuditLog::query()->where('action', 'tenant_impersonation.started')->sole();
        $this->assertSame($central->id, $started->actor_id);
        $this->assertSame($owner->id, $started->metadata['actor_id']);
    }

    public function test_a_token_for_one_user_cannot_authenticate_another_user(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');
        $writer = $this->writer($tenant, 'ada@alpha.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertOk();

        $token = ImpersonationToken::query()->sole();
        $token->forceFill(['user_id' => (string) $writer->id])->save();

        $this->post('http://alpha.localhost/impersonate', ['token' => $token->token])
            ->assertForbidden();

        $this->assertGuest('writer');
        $this->assertSame(0, ImpersonationToken::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'impersonation.started')->count());
    }

    public function test_provisioning_and_failed_tenants_cannot_be_impersonated(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');
        $super = User::factory()->superAdmin()->create();

        foreach ([TenantStatus::Provisioning, TenantStatus::Failed] as $status) {
            $tenant->forceFill(['status' => $status])->save();

            $this->actingAs($super)
                ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
                ->assertStatus(409);
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function test_losing_ownership_during_the_second_level_returns_to_central_instead_of_the_admin(): void
    {
        [$tenant, $owner, $jane, $central] = $this->chain();

        $tenant->run(function () use ($owner): void {
            DB::table('users')->where('id', $owner->id)->update(['is_owner' => false]);
        });

        $this->post('http://alpha.localhost/impersonation/stop')
            ->assertRedirect(route('admin.tenants.writers.index', $tenant));

        $this->assertGuest('writer');

        $this->app['auth']->forgetGuards();

        $this->get('http://alpha.localhost/admin')->assertRedirect(route('writer.login', absolute: false));

        $tenantStop = AuditLog::query()->where('action', 'tenant_impersonation.stopped')->sole();
        $platformStop = AuditLog::query()->where('action', 'impersonation.stopped')->sole();

        $this->assertSame($central->id, $tenantStop->actor_id);
        $this->assertSame($central->id, $platformStop->actor_id);
        $this->assertNotEmpty($tenantStop->metadata['ended_at']);
        $this->assertNotEmpty($platformStop->metadata['ended_at']);
        $this->assertSame($jane->email, $tenantStop->metadata['previous_identity']);
        $this->assertArrayNotHasKey('token', $tenantStop->metadata);
    }

    public function test_an_ordinary_tenant_admin_can_still_impersonate_a_user_without_a_central_admin(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $admin = $this->writer($tenant, 'admin@alpha.test', 'Admin', TenantUserRole::Admin);
        $writer = $this->writer($tenant, 'ada@alpha.test', 'Ada');

        $this->actingAs($admin, 'writer')
            ->post('http://alpha.localhost/admin/users/'.$writer->id.'/impersonate')
            ->assertRedirect(route('tenant.app.dashboard', absolute: false));

        $started = AuditLog::query()->where('action', 'tenant_impersonation.started')->sole();
        $this->assertNull($started->actor_id);
        $this->assertSame($admin->id, $started->metadata['actor_id']);
        $this->assertSame('ada@alpha.test', $started->metadata['new_identity']);
        $this->assertArrayNotHasKey('token', $started->metadata);

        $this->post('http://alpha.localhost/impersonation/stop')
            ->assertRedirect(route('tenant.admin.users.index', absolute: false));

        $this->app['auth']->forgetGuards();

        $this->get('http://alpha.localhost/admin/users')
            ->assertOk();

        $this->assertNull(AuditLog::query()->where('action', 'tenant_impersonation.stopped')->sole()->actor_id);
    }

    public function test_logout_at_level_two_closes_both_hops_and_leaves_nobody_signed_in_on_the_tenant(): void
    {
        [$tenant, , $jane, $central] = $this->chain();

        $this->post('http://alpha.localhost/logout')
            ->assertRedirect(route('admin.tenants.writers.index', $tenant));

        $this->assertGuest('writer');

        $userStop = AuditLog::query()->where('action', 'tenant_impersonation.stopped')->sole();
        $platformStop = AuditLog::query()->where('action', 'impersonation.stopped')->sole();
        $chainId = AuditLog::query()->where('action', 'impersonation.started')->sole()->metadata['chain_id'];

        $this->assertSame($central->id, $userStop->actor_id);
        $this->assertSame($central->id, $platformStop->actor_id);
        $this->assertSame(2, $userStop->metadata['level']);
        $this->assertSame(1, $platformStop->metadata['level']);
        $this->assertSame($chainId, $userStop->metadata['chain_id']);
        $this->assertSame($chainId, $platformStop->metadata['chain_id']);
        $this->assertSame($jane->email, $userStop->metadata['previous_identity']);
        $this->assertSame($central->email, $userStop->metadata['new_identity']);
        $this->assertNotEmpty($userStop->metadata['started_at']);
        $this->assertNotEmpty($userStop->metadata['ended_at']);
        $this->assertNotEmpty($platformStop->metadata['started_at']);
        $this->assertNotEmpty($platformStop->metadata['ended_at']);
        $this->assertArrayNotHasKey('token', $userStop->metadata);
        $this->assertArrayNotHasKey('token', $platformStop->metadata);

        $this->app['auth']->forgetGuards();

        $this->get('http://alpha.localhost/app')->assertRedirect(route('writer.login', absolute: false));
        $this->get('http://alpha.localhost/admin')->assertRedirect(route('writer.login', absolute: false));
        $this->assertGuest('writer');
    }

    /**
     * @return array{0: Tenant, 1: Writer, 2: Writer, 3: User}
     */
    private function chain(): array
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Acme Admin');
        $jane = $this->writer($tenant, 'jane@alpha.test', 'Jane');
        $central = User::factory()->superAdmin()->create(['name' => 'Sami']);

        $this->actingAs($central)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertOk();

        $token = ImpersonationToken::query()->sole()->token;

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])
            ->assertRedirect('http://alpha.localhost/admin');

        $this->post('http://alpha.localhost/admin/users/'.$jane->id.'/impersonate')
            ->assertRedirect(route('tenant.app.dashboard', absolute: false));

        $this->assertAuthenticatedAs($jane, 'writer');

        return [$tenant, $owner, $jane, $central];
    }

    private function createTenant(string $domain, string $name): Tenant
    {
        $tenant = Tenant::create(['name' => $name]);
        $tenant->createDomain($domain);

        return $tenant;
    }

    private function owner(Tenant $tenant, string $email, string $name = 'Owner'): Writer
    {
        return $tenant->run(function () use ($email, $name) {
            $writer = new Writer;
            $writer->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => 'password',
                'role' => TenantUserRole::Admin,
                'is_owner' => true,
            ])->save();

            return $writer;
        });
    }

    private function writer(Tenant $tenant, string $email, string $name = 'Writer', TenantUserRole $role = TenantUserRole::Writer): Writer
    {
        return $tenant->run(function () use ($email, $name, $role) {
            $writer = new Writer;
            $writer->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => 'password',
                'role' => $role,
            ])->save();

            return $writer;
        });
    }
}
