<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use App\Models\Writer;
use App\Support\TenantLifecycle;
use App\Support\TenantOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use stdClass;
use Tests\TestCase;
use Throwable;

class FirstAdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $logged = [];

    /** @var array<int, stdClass> */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['platform.domain' => 'platform.test']);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->failures as $failure) {
            $failure->on = false;
        }

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if (Schema::hasTable('tenants')) {
            Tenant::query()->get()->each(function (Tenant $tenant) {
                $id = $tenant->id;
                $tenant->delete();
                File::deleteDirectory(storage_path('tenant'.$id));
            });
        }

        parent::tearDown();
    }

    public function test_the_wizard_generates_the_first_admin_password_on_the_server(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.store'), $this->wizardPayload())
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHasNoErrors();

        $tenant = Tenant::query()->findOrFail('acme');
        $credential = TenantOwner::credential($tenant);
        $password = $credential->password;

        $this->assertSame(TenantOwner::PASSWORD_LENGTH, strlen($password));
        $this->assertMatchesRegularExpression('/[a-z]/', $password);
        $this->assertMatchesRegularExpression('/[A-Z]/', $password);
        $this->assertMatchesRegularExpression('/[0-9]/', $password);

        $tenant->run(function () use ($password, $credential): void {
            $owner = Writer::query()->sole();
            $storedHash = DB::table('users')->where('id', $owner->id)->value('password');

            $this->assertSame($credential->tenant_user_id, $owner->id);
            $this->assertTrue($owner->isOwner());
            $this->assertSame(TenantUserRole::Admin, $owner->role);
            $this->assertNotSame($password, $storedHash);
            $this->assertTrue(Hash::isHashed($storedHash));
            $this->assertTrue(Hash::check($password, $storedHash));
        });

        $raw = DB::table('tenant_owner_credentials')->where('tenant_id', 'acme')->value('password');
        $this->assertNotSame($password, $raw);
        $this->assertStringNotContainsString($password, $raw);
        $this->assertSame($password, Crypt::decryptString($raw));
    }

    public function test_client_supplied_passwords_are_rejected_and_never_flashed(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['admin_password', 'admin_password_confirmation', 'password', 'password_confirmation'] as $field) {
            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.create.validate', 3), [
                    'admin_name' => 'Owner',
                    'admin_email' => 'owner@acme.test',
                    $field => 'Chosen-Password-123',
                ])
                ->assertSessionHasErrors($field)
                ->assertSessionMissing('_old_input.'.$field);

            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.store'), $this->wizardPayload([$field => 'Chosen-Password-123']))
                ->assertRedirect(route('admin.tenants.create'))
                ->assertSessionHasErrors($field)
                ->assertSessionHas('_old_input.admin_email')
                ->assertSessionMissing('_old_input.'.$field);

            $this->assertStringNotContainsString('Chosen-Password-123', serialize(session()->all()));
        }

        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, TenantOwnerCredential::query()->count());
    }

    public function test_the_generated_password_never_reaches_session_props_audit_or_logs(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)->post(route('admin.tenants.store'), $this->wizardPayload());
        $password = TenantOwner::credential(Tenant::query()->findOrFail('acme'))->password;

        $this->assertStringNotContainsString($password, serialize(session()->all()));

        $show = $this->actingAs($superAdmin)->get(route('admin.tenants.show', 'acme'));
        $show->assertOk()
            ->assertDontSee($password, false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownerCredentials.email', 'owner@acme.test')
                ->where('ownerCredentials.login_url', 'http://acme.platform.test/login')
                ->where('ownerCredentials.available', true)
                ->missing('ownerCredentials.password'));

        $this->actingAs($superAdmin)->get(route('admin.tenants.index'))->assertDontSee($password, false);
        $this->actingAs($superAdmin)->get(route('admin.tenants.writers.index', 'acme'))->assertDontSee($password, false);
        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'acme'))->assertOk();

        $this->assertStringNotContainsString($password, serialize(session()->all()));
        $this->assertStringNotContainsString($password, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($password, implode("\n", $this->logged));
        $this->assertStringNotContainsString($password, json_encode(TenantOwnerCredential::query()->get()->toArray()));
        $this->assertStringNotContainsString($password, json_encode(Tenant::query()->findOrFail('acme')->toArray()));
    }

    public function test_a_failed_provisioning_leaves_no_owner_credential(): void
    {
        TenantOwnerCredential::creating(fn () => throw new RuntimeException('Central database unavailable.'));

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.store'), $this->wizardPayload())
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('error');

        $tenant = Tenant::query()->findOrFail('acme');
        $this->assertTrue($tenant->isFailed());
        $this->assertSame(0, TenantOwnerCredential::query()->count());
        $this->assertStringNotContainsString('Central database unavailable.', (string) $tenant->provisioning_error);
        $this->assertStringNotContainsString('Central database unavailable.', serialize(session()->all()));
    }

    public function test_ownership_cannot_be_assigned_through_user_forms(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);

        $tenant->run(function (): void {
            $writer = Writer::create(['name' => 'Ada', 'email' => 'ada@alpha.test', 'password' => 'password', 'is_owner' => true]);
            $this->assertFalse($writer->fresh()->isOwner());
        });

        $this->actingAs($owner, 'writer')
            ->post('http://alpha.localhost/admin/users', [
                'name' => 'Blair',
                'email' => 'blair@alpha.test',
                'role' => TenantUserRole::Admin->value,
                'password' => 'password',
                'password_confirmation' => 'password',
                'is_owner' => '1',
            ])
            ->assertRedirect();

        $blair = $tenant->run(fn () => Writer::query()->where('email', 'blair@alpha.test')->sole());

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$blair->id, [
                'name' => 'Blair',
                'email' => 'blair@alpha.test',
                'role' => TenantUserRole::Admin->value,
                'is_owner' => '1',
            ])
            ->assertRedirect();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.writers.store', 'alpha'), [
                'name' => 'Cora',
                'email' => 'cora@alpha.test',
                'password' => 'secret-password',
                'password_confirmation' => 'secret-password',
                'role' => TenantUserRole::Admin->value,
                'is_owner' => '1',
            ])
            ->assertRedirect();

        $tenant->run(function (): void {
            $this->assertSame(['owner@alpha.test'], Writer::query()->where('is_owner', true)->pluck('email')->all());
        });
    }

    public function test_other_admins_cannot_delete_demote_or_take_over_the_owner(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $other = $this->admin($tenant, 'second@alpha.test');

        $this->actingAs($other, 'writer')
            ->get('http://alpha.localhost/admin/users')
            ->assertInertia(fn (Assert $page) => $page
                ->where('users', fn ($users) => collect($users)->contains(fn ($user) => $user['email'] === 'owner@alpha.test'
                    && $user['is_owner'] === true
                    && $user['can_delete'] === false
                    && $user['can_change_role'] === false
                    && $user['can_change_credentials'] === false)));

        $this->actingAs($other, 'writer')
            ->delete('http://alpha.localhost/admin/users/'.$owner->id)
            ->assertForbidden();

        $this->actingAs($other, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['role' => TenantUserRole::Writer->value]))
            ->assertForbidden();

        $this->actingAs($other, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['email' => 'stolen@alpha.test']))
            ->assertForbidden();

        $this->actingAs($other, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate([
                'password' => 'taken-over-password',
                'password_confirmation' => 'taken-over-password',
            ]))
            ->assertForbidden();

        $this->actingAs($other, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['name' => 'Renamed Owner']))
            ->assertRedirect();

        $password = TenantOwner::credential($tenant)->password;

        $tenant->run(function () use ($owner, $password): void {
            $fresh = $owner->fresh();

            $this->assertNotNull($fresh);
            $this->assertSame('Renamed Owner', $fresh->name);
            $this->assertSame('owner@alpha.test', $fresh->email);
            $this->assertSame(TenantUserRole::Admin, $fresh->role);
            $this->assertTrue($fresh->isOwner());
            $this->assertTrue(Hash::check($password, $fresh->password));
        });
    }

    public function test_the_owner_cannot_demote_or_delete_themselves(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $this->admin($tenant, 'second@alpha.test');

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['role' => TenantUserRole::Writer->value]))
            ->assertForbidden();

        $this->actingAs($owner, 'writer')
            ->delete('http://alpha.localhost/admin/users/'.$owner->id)
            ->assertForbidden();

        $tenant->run(fn () => $this->assertSame(TenantUserRole::Admin, $owner->fresh()->role));
    }

    public function test_writers_cannot_touch_the_owner_and_non_owner_admins_keep_the_existing_rules(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $second = $this->admin($tenant, 'second@alpha.test');
        $writer = $tenant->run(fn () => Writer::create(['name' => 'Ada', 'email' => 'ada@alpha.test', 'password' => 'password']));

        $this->actingAs($writer, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['role' => TenantUserRole::Writer->value]))
            ->assertForbidden();
        $this->actingAs($writer, 'writer')
            ->delete('http://alpha.localhost/admin/users/'.$owner->id)
            ->assertForbidden();

        $this->actingAs($second, 'writer')
            ->delete('http://alpha.localhost/admin/users/'.$second->id)
            ->assertForbidden();

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$second->id, [
                'name' => 'Second',
                'email' => 'second@alpha.test',
                'role' => TenantUserRole::Writer->value,
            ])
            ->assertRedirect();

        $this->actingAs($owner, 'writer')
            ->delete('http://alpha.localhost/admin/users/'.$second->id)
            ->assertRedirect();

        $tenant->run(function () use ($owner, $second): void {
            $this->assertNull($second->fresh());
            $this->assertTrue($owner->fresh()->isOwner());
        });
    }

    public function test_tenants_without_an_owner_are_unaffected(): void
    {
        $tenant = Tenant::create(['id' => 'legacy', 'name' => 'Legacy']);
        $tenant->createDomain('legacy.localhost');
        $first = $this->admin($tenant, 'first@legacy.test');
        $second = $this->admin($tenant, 'second@legacy.test');
        $superAdmin = User::factory()->superAdmin()->create();

        $tenant->run(fn () => $this->assertSame(0, Writer::query()->where('is_owner', true)->count()));

        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.show', 'legacy'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('ownerCredentials', null));

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'legacy'))->assertNotFound();
        $this->actingAs($superAdmin)->post(route('admin.tenants.owner-credentials.reset', 'legacy'))->assertNotFound();

        $this->actingAs($first, 'writer')
            ->put('http://legacy.localhost/admin/users/'.$second->id, [
                'name' => 'Second',
                'email' => 'second@legacy.test',
                'role' => TenantUserRole::Writer->value,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertRedirect();

        $tenant->run(function () use ($second): void {
            $this->assertSame(TenantUserRole::Writer, $second->fresh()->role);
            $this->assertSame(0, Writer::query()->where('is_owner', true)->count());
        });

        $this->assertSame(0, TenantOwnerCredential::query()->count());
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_password_changed')->exists());
    }

    public function test_only_super_admins_can_reveal_and_every_reveal_is_audited(): void
    {
        $tenant = $this->provision();
        $password = TenantOwner::credential($tenant)->password;
        $ownerId = $this->owner($tenant)->id;
        $superAdmin = User::factory()->superAdmin()->create();

        foreach ([1, 2] as $count) {
            $this->actingAs($superAdmin)
                ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
                ->assertOk()
                ->assertExactJson(['password' => $password])
                ->assertHeader('Cache-Control', 'no-store, private');

            $this->assertSame($count, AuditLog::query()->where('action', 'tenant.owner_credentials_revealed')->count());
        }

        $log = AuditLog::query()->where('action', 'tenant.owner_credentials_revealed')->latest('id')->first();
        $this->assertSame($superAdmin->id, $log->actor_id);
        $this->assertSame($superAdmin->email, $log->actor_email);
        $this->assertSame('alpha', $log->tenant_id);
        $this->assertSame(['tenant_user_id' => $ownerId], $log->metadata);
        $this->assertNotNull($log->created_at);

        $this->get(route('admin.tenants.show', 'alpha'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.can.manageOwnerCredentials', true));
    }

    public function test_revealing_credentials_is_rate_limited(): void
    {
        $this->provision();
        $superAdmin = User::factory()->superAdmin()->create();

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->actingAs($superAdmin)
                ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
                ->assertOk();
        }

        $this->actingAs($superAdmin)
            ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
            ->assertStatus(429);

        $this->assertSame(20, AuditLog::query()->where('action', 'tenant.owner_credentials_revealed')->count());
    }

    public function test_support_guests_and_tenant_users_cannot_reveal_or_reset(): void
    {
        $tenant = $this->provision();
        $password = TenantOwner::credential($tenant)->password;
        $owner = $this->owner($tenant);
        $support = User::factory()->support()->create();

        $this->actingAs($support)
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertOk()
            ->assertDontSee($password, false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownerCredentials.available', true)
                ->where('auth.can.manageOwnerCredentials', false));

        $this->actingAs($support)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertForbidden();
        $this->actingAs($support)->post(route('admin.tenants.owner-credentials.reset', 'alpha'))->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertUnauthorized();
        $this->post(route('admin.tenants.owner-credentials.reset', 'alpha'))->assertRedirect(route('login'));

        $this->actingAs($owner, 'writer')
            ->postJson('http://alpha.localhost/admin/tenants/alpha/owner-credentials/reveal')
            ->assertNotFound();
        $this->actingAs($owner, 'writer')
            ->post('http://alpha.localhost/admin/tenants/alpha/owner-credentials/reset')
            ->assertNotFound();
        $this->actingAs($owner, 'writer')
            ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
            ->assertForbidden();
        $this->actingAs($owner, 'writer')
            ->post(route('admin.tenants.owner-credentials.reset', 'alpha'))
            ->assertForbidden();

        $this->assertSame($password, TenantOwner::credential($tenant)->password);
        $this->assertFalse(AuditLog::query()->whereIn('action', ['tenant.owner_credentials_revealed', 'tenant.owner_password_reset'])->exists());
    }

    public function test_credentials_are_hidden_while_the_tenant_is_suspended(): void
    {
        $tenant = $this->provision();
        $this->assertTrue($tenant->suspend());
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertInertia(fn (Assert $page) => $page->where('ownerCredentials', null));

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertForbidden();
        $this->actingAs($superAdmin)->post(route('admin.tenants.owner-credentials.reset', 'alpha'))->assertForbidden();
        $this->assertFalse(AuditLog::query()->whereIn('action', ['tenant.owner_credentials_revealed', 'tenant.owner_password_reset'])->exists());
    }

    public function test_a_stale_credential_is_never_revealed_when_clearing_it_failed(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $password = TenantOwner::credential($tenant)->password;
        $raw = DB::table('tenant_owner_credentials')->value('password');
        $superAdmin = User::factory()->superAdmin()->create();
        $centralDown = $this->failCentralStatements('update "tenant_owner_credentials"');

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate([
                'password' => 'brand-new-password',
                'password_confirmation' => 'brand-new-password',
                'current_password' => $password,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $tenant->run(fn () => $this->assertTrue(Hash::check('brand-new-password', $owner->fresh()->password)));
        $this->assertSame($raw, DB::table('tenant_owner_credentials')->value('password'));

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertNotFound();
        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertOk()
            ->assertDontSee($password, false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownerCredentials.available', false)
                ->where('ownerCredentials.email', 'owner@alpha.test'));

        $centralDown->on = false;

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertNotFound();
        $this->assertNull(DB::table('tenant_owner_credentials')->value('password'));

        $log = AuditLog::query()->where('action', 'tenant.owner_credentials_invalidated')->sole();
        $this->assertSame('alpha', $log->tenant_id);
        $this->assertSame(['tenant_user_id' => $owner->id, 'reason' => 'password_mismatch'], $log->metadata);
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_credentials_revealed')->exists());
    }

    public function test_reset_failures_never_leave_an_outdated_password_revealable(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $original = TenantOwner::credential($tenant)->password;
        $raw = DB::table('tenant_owner_credentials')->value('password');
        $superAdmin = User::factory()->superAdmin()->create();
        $reveal = fn () => $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'));
        $reset = fn () => $this->actingAs($superAdmin)
            ->post(route('admin.tenants.owner-credentials.reset', 'alpha'))
            ->assertRedirect(route('admin.tenants.show', 'alpha'));

        // The tenant database fails before anything changes: the old password stays valid.
        $tenantDown = new stdClass;
        $tenantDown->on = true;
        Writer::retrieved(function () use ($tenantDown): void {
            if ($tenantDown->on) {
                throw new RuntimeException('Tenant database unavailable.');
            }
        });
        $reset()->assertSessionHas('error');
        $tenantDown->on = false;

        $this->assertSame($raw, DB::table('tenant_owner_credentials')->value('password'));
        $reveal()->assertExactJson(['password' => $original]);

        // Storing the new copy fails after the tenant hash changed: the old copy is refused.
        $centralDown = $this->failCentralStatements('update "tenant_owner_credentials"');
        $reset()->assertSessionHas('error');

        $tenant->run(fn () => $this->assertFalse(Hash::check($original, $owner->fresh()->password)));
        $this->assertSame($raw, DB::table('tenant_owner_credentials')->value('password'));
        $reveal()->assertNotFound();
        $centralDown->on = false;

        // Writing the audit entry fails: the new copy is rolled back with it and nothing stale is shown.
        $reset()->assertSessionHas('success');
        $current = TenantOwner::credential($tenant)->password;
        $currentRaw = DB::table('tenant_owner_credentials')->value('password');
        $auditDown = new stdClass;
        $auditDown->on = true;
        AuditLog::creating(function () use ($auditDown): void {
            if ($auditDown->on) {
                throw new RuntimeException('Central database unavailable.');
            }
        });
        $reset()->assertSessionHas('error');
        $auditDown->on = false;

        $this->assertSame($currentRaw, DB::table('tenant_owner_credentials')->value('password'));
        $tenant->run(fn () => $this->assertFalse(Hash::check($current, $owner->fresh()->password)));
        $reveal()->assertNotFound();
        $this->assertNull(DB::table('tenant_owner_credentials')->value('password'));

        // Recovery: a new reset makes the card usable again.
        $reset()->assertSessionHas('success');
        $new = TenantOwner::credential($tenant)->password;
        $reveal()->assertExactJson(['password' => $new]);
        $tenant->run(fn () => $this->assertTrue(Hash::check($new, $owner->fresh()->password)));
        $this->assertSame(2, AuditLog::query()->where('action', 'tenant.owner_password_reset')->count());
        $this->assertSame(
            ['password_mismatch'],
            AuditLog::query()->where('action', 'tenant.owner_credentials_invalidated')->get()->pluck('metadata.reason')->unique()->values()->all(),
        );
    }

    public function test_reveal_requires_the_recorded_user_to_still_be_the_owner(): void
    {
        $alpha = $this->provision();
        $alphaOwner = $this->owner($alpha);
        $superAdmin = User::factory()->superAdmin()->create();

        $alpha->run(fn () => DB::table('users')->where('id', $alphaOwner->id)->update(['is_owner' => false]));

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertNotFound();
        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownerCredentials.available', false)
                ->where('ownerCredentials.email', null));
        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.owner-credentials.reset', 'alpha'))
            ->assertSessionHas('error');
        $this->assertFalse(TenantOwner::credential($alpha)->hasPassword());

        $beta = $this->provision('beta', 'beta.localhost');
        $other = $this->admin($beta, 'second@beta.test');
        TenantOwnerCredential::query()->where('tenant_id', 'beta')->update(['tenant_user_id' => $other->id]);
        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'beta'))->assertNotFound();

        $gamma = $this->provision('gamma', 'gamma.localhost');
        TenantOwnerCredential::query()->where('tenant_id', 'gamma')->update(['tenant_user_id' => 999]);
        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'gamma'))->assertNotFound();

        $this->assertSame(
            ['alpha' => 'not_owner', 'beta' => 'not_owner', 'gamma' => 'owner_missing'],
            AuditLog::query()->where('action', 'tenant.owner_credentials_invalidated')->orderBy('id')->get()
                ->mapWithKeys(fn (AuditLog $log) => [$log->tenant_id => $log->metadata['reason']])->all(),
        );
        $this->assertFalse(AuditLog::query()->whereIn('action', ['tenant.owner_credentials_revealed', 'tenant.owner_password_reset'])->exists());
        $this->assertSame(0, TenantOwnerCredential::query()->whereNotNull('password')->count());
    }

    public function test_reveal_fails_closed_when_the_tenant_database_cannot_be_checked(): void
    {
        $this->provision();
        $raw = DB::table('tenant_owner_credentials')->value('password');
        $superAdmin = User::factory()->superAdmin()->create();
        Writer::retrieved(fn () => throw new RuntimeException('Tenant database unavailable.'));

        $this->actingAs($superAdmin)->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertStatus(503);
        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('ownerCredentials.available', false));

        $this->assertSame($raw, DB::table('tenant_owner_credentials')->value('password'));
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'tenant.owner_credentials_%')->exists());
    }

    public function test_an_undecryptable_credential_is_reported_unavailable(): void
    {
        $this->provision();
        DB::table('tenant_owner_credentials')->update(['password' => 'not-an-encrypted-payload']);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
            ->assertNotFound();

        $this->assertNull(DB::table('tenant_owner_credentials')->value('password'));
        $this->assertSame('undecryptable', AuditLog::query()->where('action', 'tenant.owner_credentials_invalidated')->sole()->metadata['reason']);
    }

    public function test_exception_traces_never_contain_the_generated_password(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $captured = [];
        $failing = new stdClass;
        $failing->on = true;
        TenantOwnerCredential::saving(function (TenantOwnerCredential $credential) use (&$captured, $failing): void {
            if ($failing->on) {
                $captured[] = $credential->password;

                throw new RuntimeException('Central database unavailable.');
            }
        });

        try {
            $traces = [];

            try {
                $this->provision();
            } catch (Throwable $exception) {
                $traces[] = $this->traceOf($exception);
            }

            $failing->on = false;
            $tenant = $this->provision('beta', 'beta.localhost');
            $failing->on = true;

            try {
                TenantOwner::resetPassword($tenant, TenantOwner::credential($tenant), null);
            } catch (Throwable $exception) {
                $traces[] = $this->traceOf($exception);
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(2, $captured);
        $this->assertCount(2, $traces);

        foreach ($traces as $index => $trace) {
            $this->assertStringContainsString('storeCredential(', $trace);
            $this->assertStringContainsString('SensitiveParameterValue', $trace);
            $this->assertStringNotContainsString(substr($captured[$index], 0, 12), $trace);
        }
    }

    public function test_the_owner_changing_their_password_clears_the_central_credential(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $password = TenantOwner::credential($tenant)->password;

        $this->actingAs($owner, 'writer')->get('http://alpha.localhost/admin/users/'.$owner->id.'/edit')->assertOk();
        $this->actingAs($owner, 'writer')->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate(['name' => 'Owner Renamed']))->assertRedirect();

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate([
                'password' => 'brand-new-password',
                'password_confirmation' => 'different-password',
                'current_password' => $password,
            ]))
            ->assertSessionHasErrors('password');

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate([
                'password' => 'brand-new-password',
                'password_confirmation' => 'brand-new-password',
                'current_password' => 'wrong-password',
            ]))
            ->assertSessionHasErrors('current_password');

        $this->assertSame($password, TenantOwner::credential($tenant)->password);
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_password_changed')->exists());

        $this->actingAs($owner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$owner->id, $this->ownerUpdate([
                'password' => 'brand-new-password',
                'password_confirmation' => 'brand-new-password',
                'current_password' => $password,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $credential = TenantOwner::credential($tenant);
        $this->assertFalse($credential->hasPassword());
        $this->assertNull(DB::table('tenant_owner_credentials')->where('tenant_id', 'alpha')->value('password'));
        $this->assertSame($owner->id, $credential->tenant_user_id);
        $tenant->run(fn () => $this->assertTrue(Hash::check('brand-new-password', $owner->fresh()->password)));

        $log = AuditLog::query()->where('action', 'tenant.owner_password_changed')->sole();
        $this->assertNull($log->actor_id);
        $this->assertSame('alpha', $log->tenant_id);
        $this->assertSame(['tenant_user_id' => $owner->id, 'credential_cleared' => true], $log->metadata);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('admin.tenants.show', 'alpha'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownerCredentials.available', false)
                ->where('ownerCredentials.email', 'owner@alpha.test'));

        $this->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))->assertNotFound();
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_credentials_revealed')->exists());
    }

    public function test_other_users_password_changes_and_other_tenants_keep_the_credential(): void
    {
        $alpha = $this->provision();
        $beta = $this->provision('beta', 'beta.localhost');
        $alphaOwner = $this->owner($alpha);
        $alphaPassword = TenantOwner::credential($alpha)->password;
        $betaPassword = TenantOwner::credential($beta)->password;
        $writer = $alpha->run(fn () => Writer::create(['name' => 'Ada', 'email' => 'ada@alpha.test', 'password' => 'password']));

        $this->actingAs($alphaOwner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$writer->id, [
                'name' => 'Ada',
                'email' => 'ada@alpha.test',
                'role' => TenantUserRole::Writer->value,
                'password' => 'writer-new-password',
                'password_confirmation' => 'writer-new-password',
            ])
            ->assertRedirect();

        $this->assertSame($alphaPassword, TenantOwner::credential($alpha)->password);

        $this->actingAs($alphaOwner, 'writer')
            ->put('http://alpha.localhost/admin/users/'.$alphaOwner->id, $this->ownerUpdate([
                'password' => 'brand-new-password',
                'password_confirmation' => 'brand-new-password',
                'current_password' => $alphaPassword,
            ]))
            ->assertRedirect();

        $this->assertFalse(TenantOwner::credential($alpha)->hasPassword());
        $this->assertSame($betaPassword, TenantOwner::credential($beta)->password);
    }

    public function test_a_super_admin_reset_gives_only_the_owner_a_new_generated_password(): void
    {
        $tenant = $this->provision();
        $owner = $this->owner($tenant);
        $other = $this->admin($tenant, 'second@alpha.test');
        $original = TenantOwner::credential($tenant)->password;
        $superAdmin = User::factory()->superAdmin()->create();
        $centralUsers = DB::table('users')->orderBy('id')->get(['id', 'email', 'password'])->toArray();
        $otherHash = $tenant->run(fn () => $other->fresh()->password);

        TenantOwnerCredential::query()->update(['password' => null]);

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.owner-credentials.reset', 'alpha'), ['password' => 'Chosen-Password-123'])
            ->assertRedirect(route('admin.tenants.show', 'alpha'))
            ->assertSessionHas('success');

        $new = TenantOwner::credential($tenant)->password;

        $this->assertNotNull($new);
        $this->assertNotSame($original, $new);
        $this->assertNotSame('Chosen-Password-123', $new);
        $this->assertSame(TenantOwner::PASSWORD_LENGTH, strlen($new));

        $tenant->run(function () use ($owner, $other, $new, $otherHash): void {
            $this->assertTrue(Hash::check($new, $owner->fresh()->password));
            $this->assertSame($otherHash, $other->fresh()->password);
        });

        $this->assertEquals($centralUsers, DB::table('users')->orderBy('id')->get(['id', 'email', 'password'])->toArray());

        $log = AuditLog::query()->where('action', 'tenant.owner_password_reset')->sole();
        $this->assertSame($superAdmin->id, $log->actor_id);
        $this->assertSame('alpha', $log->tenant_id);
        $this->assertSame(['tenant_user_id' => $owner->id], $log->metadata);
        $this->assertStringNotContainsString($new, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($new, implode("\n", $this->logged));
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_password_changed')->exists());

        $this->actingAs($superAdmin)
            ->postJson(route('admin.tenants.owner-credentials.reveal', 'alpha'))
            ->assertExactJson(['password' => $new]);

        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->post('http://alpha.localhost/login', ['email' => 'owner@alpha.test', 'password' => $new])
            ->assertRedirect('http://alpha.localhost/admin');
    }

    public function test_a_reset_never_targets_a_user_who_is_not_the_owner(): void
    {
        $tenant = $this->provision();
        $other = $this->admin($tenant, 'second@alpha.test');
        $otherHash = $tenant->run(fn () => $other->fresh()->password);

        TenantOwnerCredential::query()->update(['password' => null, 'tenant_user_id' => $other->id]);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.owner-credentials.reset', 'alpha'))
            ->assertRedirect(route('admin.tenants.show', 'alpha'))
            ->assertSessionHas('error');

        $tenant->run(fn () => $this->assertSame($otherHash, $other->fresh()->password));
        $this->assertFalse(TenantOwner::credential($tenant)->hasPassword());
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.owner_password_reset')->exists());
    }

    public function test_deleting_a_tenant_removes_its_credential(): void
    {
        $tenant = $this->provision();
        $this->assertTrue($tenant->suspend());

        TenantLifecycle::delete($tenant);

        $this->assertSame(0, TenantOwnerCredential::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function wizardPayload(array $overrides = []): array
    {
        return [
            'name' => 'Acme',
            'tenant_id' => 'acme',
            'subdomain' => 'acme',
            'primary_domain' => 'subdomain',
            'admin_name' => 'Acme Owner',
            'admin_email' => 'owner@acme.test',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function ownerUpdate(array $overrides = []): array
    {
        return [
            'name' => 'Owner',
            'email' => 'owner@alpha.test',
            'role' => TenantUserRole::Admin->value,
            ...$overrides,
        ];
    }

    private function provision(string $id = 'alpha', string $domain = 'alpha.localhost'): Tenant
    {
        return TenantLifecycle::provision(
            ['id' => $id, 'name' => ucfirst($id)],
            [$domain],
            ['name' => 'Owner', 'email' => 'owner@'.$id.'.test'],
        );
    }

    private function failCentralStatements(string $prefix): stdClass
    {
        $failure = new stdClass;
        $failure->on = true;
        $this->failures[] = $failure;

        DB::connection(config('tenancy.database.central_connection'))
            ->beforeExecuting(function (string $query) use ($failure, $prefix): void {
                if ($failure->on && str_starts_with($query, $prefix)) {
                    throw new RuntimeException('Central database unavailable.');
                }
            });

        return $failure;
    }

    private function traceOf(Throwable $exception): string
    {
        $trace = '';

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $trace .= $current->getTraceAsString()."\n";
        }

        return $trace;
    }

    private function owner(Tenant $tenant): Writer
    {
        return $tenant->run(fn () => Writer::query()->whereKey(TenantOwner::credential($tenant)->tenant_user_id)->sole());
    }

    private function admin(Tenant $tenant, string $email): Writer
    {
        return $tenant->run(function () use ($email): Writer {
            $writer = new Writer;
            $writer->forceFill([
                'name' => 'Admin',
                'email' => $email,
                'password' => 'password',
                'role' => TenantUserRole::Admin,
            ])->save();

            return $writer;
        });
    }
}
