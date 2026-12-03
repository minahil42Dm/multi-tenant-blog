<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Writer;
use App\Support\Impersonation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Tests\TestCase;

class ImpersonationTest extends TestCase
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

    public function test_only_a_super_admin_can_impersonate_the_default_owner_and_the_token_stays_out_of_the_url(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Owner');
        $writer = $this->writer($tenant, 'ada@alpha.test');
        $otherAdmin = $this->writer($tenant, 'extra@alpha.test', 'Extra', TenantUserRole::Admin);

        $support = User::factory()->support()->create();
        $this->actingAs($support)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertForbidden();
        $this->actingAs($support)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $otherAdmin->id]))
            ->assertForbidden();
        $this->actingAs($support)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertForbidden();

        $super = User::factory()->superAdmin()->create();
        $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertForbidden();
        $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $otherAdmin->id]))
            ->assertForbidden();

        $response = $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertOk()
            ->assertSee('action="http://alpha.localhost/impersonate"', false)
            ->assertSee('Signing in as owner@alpha.test');

        $token = ImpersonationToken::query()->sole();

        $this->assertSame(128, strlen($token->token));
        $this->assertSame((string) $owner->id, (string) $token->user_id);
        $this->assertSame('writer', $token->auth_guard);
        $this->assertStringContainsString('name="token" value="'.$token->token.'"', $response->getContent());
        $this->assertStringNotContainsString('?token', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    public function test_the_token_signs_the_admin_in_on_the_tenant_domain_with_a_banner(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Owner');
        $super = User::factory()->superAdmin()->create([
            'name' => 'Platform Owner',
            'email' => 'root@platform.test',
        ]);

        $this->startImpersonation($super, $tenant, $owner)
            ->assertRedirect('http://alpha.localhost/admin');

        $this->assertAuthenticatedAs($owner, 'writer');
        $this->assertSame(0, ImpersonationToken::query()->count());

        $this->get('http://alpha.localhost/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('impersonation', [
                'level' => 'platform',
                'depth' => 1,
                'chain' => [
                    ['name' => 'Platform Owner', 'email' => 'root@platform.test', 'label' => 'central'],
                    ['name' => 'Owner', 'email' => 'owner@alpha.test', 'label' => 'admin'],
                ],
                'writer_name' => 'Owner',
                'writer_email' => 'owner@alpha.test',
                'impersonator_name' => 'Platform Owner',
                'impersonator_email' => 'root@platform.test',
                'impersonator_label' => 'platform administrator',
                'tenant_name' => 'Alpha',
            ]));

        $log = AuditLog::query()->where('action', 'impersonation.started')->sole();
        $this->assertSame($super->id, $log->actor_id);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('owner@alpha.test', $log->metadata['writer_email']);
        $this->assertSame(1, $log->metadata['level']);
        $this->assertArrayNotHasKey('token', $log->metadata);
    }

    public function test_a_super_admin_impersonating_a_tenant_admin_lands_in_admin_and_cannot_manage_users(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Owner');
        $writer = $this->writer($tenant, 'ada@alpha.test', 'Ada Writer');
        $super = User::factory()->superAdmin()->create([
            'name' => 'Platform Owner',
            'email' => 'root@platform.test',
        ]);

        $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertOk();

        $token = ImpersonationToken::query()->sole();
        $token->forceFill(['redirect_url' => '/app'])->save();

        $this->post('http://alpha.localhost/impersonate', ['token' => $token->token])
            ->assertRedirect('http://alpha.localhost/admin');

        $this->assertAuthenticatedAs($owner, 'writer');
        $this->get('http://alpha.localhost/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.email', 'owner@alpha.test')
                ->where('auth.area', 'tenant.admin')
                ->where('auth.can.manageUsers', false)
                ->where('impersonation.level', 'platform')
                ->where('impersonation.tenant_name', 'Alpha')
                ->where('impersonation.impersonator_name', 'Platform Owner')
                ->where('impersonation.impersonator_email', 'root@platform.test')
                ->where('impersonation.impersonator_label', 'platform administrator'));

        $this->get('http://alpha.localhost/app')->assertForbidden();
        $this->get('http://alpha.localhost/admin/users')->assertOk();
        $this->put('http://alpha.localhost/admin/users/'.$writer->id, [
            'name' => 'Ada',
            'email' => 'stolen@alpha.test',
            'role' => TenantUserRole::Admin->value,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertForbidden();

        tenancy()->initialize($tenant);

        try {
            $writer->fresh()->forceFill(['role' => TenantUserRole::Admin])->save();
            $this->fail('The role change was allowed during impersonation.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('Role changes are not allowed while impersonating.', $exception->getMessage());
        }

        $fresh = $writer->fresh();
        $this->assertSame('ada@alpha.test', $fresh->email);
        $this->assertSame(TenantUserRole::Writer, $fresh->role);
        tenancy()->end();

        $this->post('http://alpha.localhost/impersonation/stop')
            ->assertRedirect(route('admin.tenants.writers.index', $tenant));

        $this->assertGuest('writer');
        $this->assertAuthenticatedAs($super, 'web');
        $this->get(route('admin.tenants.writers.index', $tenant))->assertOk();
    }

    public function test_a_super_admin_cannot_impersonate_a_tenant_user_directly(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test', 'Ada Writer');
        $super = User::factory()->superAdmin()->create([
            'name' => 'Platform Owner',
            'email' => 'root@platform.test',
        ]);

        $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertForbidden();

        $this->assertSame(0, ImpersonationToken::query()->count());
        $this->assertGuest('writer');
    }

    public function test_tokens_are_single_use(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]));
        $token = ImpersonationToken::query()->sole()->token;

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])->assertRedirect();

        $this->freshBrowser();

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])->assertForbidden();
        $this->assertGuest('writer');
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]));
        $token = ImpersonationToken::query()->sole()->token;

        $this->travel(Impersonation::ttl() + 1)->seconds();

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])->assertForbidden();
        $this->assertGuest('writer');
        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function test_a_token_cannot_be_used_on_another_tenant(): void
    {
        $alpha = $this->createTenant('alpha.localhost', 'Alpha');
        $this->createTenant('beta.localhost', 'Beta');
        $owner = $this->owner($alpha, 'owner@alpha.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$alpha, $owner->id]));
        $token = ImpersonationToken::query()->sole()->token;

        $this->post('http://beta.localhost/impersonate', ['token' => $token])->assertForbidden();
        $this->assertGuest('writer');
    }

    public function test_malformed_and_unknown_tokens_are_rejected(): void
    {
        $this->createTenant('alpha.localhost', 'Alpha');

        $this->post('http://alpha.localhost/impersonate', [])->assertForbidden();
        $this->post('http://alpha.localhost/impersonate', ['token' => 'short'])->assertForbidden();
        $this->post('http://alpha.localhost/impersonate', ['token' => str_repeat('a', 128)])->assertForbidden();
        $this->get('http://alpha.localhost/impersonate?token='.str_repeat('a', 128))->assertStatus(405);
        $this->assertGuest('writer');
    }

    public function test_support_cannot_impersonate_a_tenant_admin_but_super_admin_can(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Owner');
        $this->writer($tenant, 'ada@alpha.test', 'Ada');

        $this->actingAs(User::factory()->support()->create())
            ->get(route('admin.tenants.writers.index', $tenant))
            ->assertInertia(fn (Assert $page) => $page
                ->where('writers.0.email', 'ada@alpha.test')
                ->where('writers.0.can_impersonate', false)
                ->where('writers.1.email', 'owner@alpha.test')
                ->where('writers.1.is_owner', true)
                ->where('writers.1.role_label', 'Tenant admin')
                ->where('writers.1.can_impersonate', false));

        $this->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))->assertForbidden();
        $this->assertSame(0, ImpersonationToken::query()->count());

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('admin.tenants.writers.index', $tenant))
            ->assertInertia(fn (Assert $page) => $page
                ->where('writers.0.can_impersonate', false)
                ->where('writers.1.can_impersonate', true));

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))
            ->assertOk();
        $this->assertSame(1, ImpersonationToken::query()->count());
    }

    public function test_impersonation_requires_the_ability_and_a_verified_account(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test');

        $this->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertRedirect(route('login'));

        $this->actingAs(User::factory()->support()->unverified()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertRedirect();

        $this->actingAs(User::factory()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertForbidden();

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function test_suspended_tenants_and_unknown_writers_cannot_be_impersonated(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test');
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, 999]))
            ->assertNotFound();

        $tenant->suspend();

        $this->actingAs($admin)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertForbidden();

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function test_a_token_issued_before_suspension_cannot_be_used(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]));
        $token = ImpersonationToken::query()->sole()->token;

        $tenant->suspend();

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])->assertStatus(503);
        $this->assertGuest('writer');
    }

    public function test_a_second_platform_token_cannot_replace_the_current_impersonation(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test', 'Owner');
        $admin = User::factory()->superAdmin()->create();

        $this->startImpersonation($admin, $tenant, $owner)->assertRedirect('http://alpha.localhost/admin');

        $this->actingAs($admin)->post(route('admin.tenants.writers.impersonate', [$tenant, $owner->id]))->assertOk();
        $token = ImpersonationToken::query()->sole()->token;

        $this->post('http://alpha.localhost/impersonate', ['token' => $token])->assertForbidden();
        $this->assertAuthenticatedAs($owner, 'writer');
    }

    public function test_stopping_restores_the_central_session_and_is_audited(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');
        $super = User::factory()->superAdmin()->create();

        $this->startImpersonation($super, $tenant, $owner);
        $this->travel(90)->seconds();

        $this->post('http://alpha.localhost/impersonation/stop')
            ->assertRedirect(route('admin.tenants.writers.index', $tenant));

        $this->assertGuest('writer');
        $this->assertNull(session(Impersonation::SESSION_KEY));
        $this->assertAuthenticatedAs($super, 'web');

        $log = AuditLog::query()->where('action', 'impersonation.stopped')->sole();
        $this->assertSame($super->id, $log->actor_id);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame(90, $log->metadata['duration_seconds']);

        $this->get(route('admin.tenants.writers.index', $tenant))->assertOk();
    }

    public function test_stopping_from_an_inertia_request_returns_an_external_location(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->startImpersonation(User::factory()->superAdmin()->create(), $tenant, $owner);

        $this->withHeaders(['X-Inertia' => 'true'])
            ->post('http://alpha.localhost/impersonation/stop')
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('admin.tenants.writers.index', $tenant));
    }

    public function test_logging_out_while_impersonating_also_stops_and_returns_to_central(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->startImpersonation(User::factory()->superAdmin()->create(), $tenant, $owner);

        $this->post('http://alpha.localhost/logout')
            ->assertRedirect(route('admin.tenants.writers.index', $tenant));

        $this->assertTrue(AuditLog::query()->where('action', 'impersonation.stopped')->exists());
    }

    public function test_stop_is_rejected_when_not_impersonating(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test');

        $this->post('http://alpha.localhost/login', ['email' => 'ada@alpha.test', 'password' => 'password']);
        $this->assertAuthenticatedAs($writer, 'writer');

        $this->post('http://alpha.localhost/impersonation/stop')->assertForbidden();
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_the_session_cannot_be_reused_on_another_tenant(): void
    {
        $alpha = $this->createTenant('alpha.localhost', 'Alpha');
        $this->createTenant('beta.localhost', 'Beta');
        $owner = $this->owner($alpha, 'owner@alpha.test');

        $cookie = collect($this->startImpersonation(User::factory()->superAdmin()->create(), $alpha, $owner)
            ->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($cookie);
        $this->app['auth']->forgetGuards();

        $this->disableCookieEncryption()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->get('http://beta.localhost/app')
            ->assertForbidden();

        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->post('http://beta.localhost/impersonation/stop')
            ->assertForbidden();

        $this->assertSame(0, AuditLog::query()->where('action', 'impersonation.stopped')->count());
    }

    public function test_email_and_password_changes_are_blocked_while_impersonating(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->owner($tenant, 'owner@alpha.test');

        $this->startImpersonation(User::factory()->superAdmin()->create(), $tenant, $owner);
        $this->get('http://alpha.localhost/admin')->assertOk();

        tenancy()->initialize($tenant);

        $impersonated = Writer::query()->findOrFail($owner->id);
        $impersonated->update(['name' => 'Renamed Writer']);
        $this->assertSame('Renamed Writer', $impersonated->fresh()->name);

        foreach ([['email' => 'evil@alpha.test'], ['password' => 'new-password']] as $change) {
            try {
                $impersonated->fresh()->update($change);
                $this->fail('The change was allowed during impersonation.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Email and password changes are not allowed while impersonating.', $exception->getMessage());
            }
        }

        $this->assertSame('owner@alpha.test', $impersonated->fresh()->email);
        tenancy()->end();
    }

    public function test_writers_cannot_reach_central_admin_routes(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test');

        $this->post('http://alpha.localhost/login', ['email' => 'ada@alpha.test', 'password' => 'password']);
        $this->assertAuthenticatedAs($writer, 'writer');

        $this->get(route('admin.tenants.index'))->assertRedirect(route('login'));
        $this->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))->assertRedirect(route('login'));
        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    private function startImpersonation(User $admin, Tenant $tenant, Writer $writer): TestResponse
    {
        $this->actingAs($admin)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $writer->id]))
            ->assertOk();

        $token = ImpersonationToken::query()->latest('created_at')->firstOrFail()->token;

        return $this->post('http://'.$tenant->primaryDomainName().'/impersonate', ['token' => $token]);
    }

    private function freshBrowser(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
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
        return $tenant->run(fn () => tap((new Writer)->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
        ]))->save());
    }
}
