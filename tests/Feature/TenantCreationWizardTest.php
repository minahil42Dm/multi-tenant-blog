<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Tenant;
use App\Models\TenantOwnerCredential;
use App\Models\User;
use App\Models\Writer;
use App\Support\TenantBranding;
use App\Support\TenantId;
use App\Support\TenantLifecycle;
use App\Support\TenantOwner;
use App\Support\TenantWizardDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class TenantCreationWizardTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $strayDatabases = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'platform.domain' => 'platform.test',
            'platform.dns.cname_target' => null,
            'platform.dns.a_record' => null,
        ]);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if (Schema::hasTable('tenants')) {
            Tenant::query()->get()->each(function (Tenant $tenant) {
                if ($tenant->logo) {
                    Storage::disk('public')->delete($tenant->logo);
                }

                $tenant->delete();
                File::deleteDirectory(storage_path('tenant'.$tenant->id));
            });
        }

        foreach ($this->strayDatabases as $path) {
            File::delete($path);
        }

        parent::tearDown();
    }

    public function test_the_wizard_page_renders_for_super_admins_only(): void
    {
        config(['platform.dns.cname_target' => 'tenants.example-host.test']);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('admin.tenants.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Tenants/Create')
                ->where('platformDomain', 'platform.test')
                ->where('dns.cname_target', 'tenants.example-host.test')
                ->where('dns.a_record', null)
                ->where('tenantIdMaxLength', 58)
                ->where('brandingDefaults.brand_color', TenantBranding::DEFAULT_COLOR)
                ->where('brandingDefaults.accent_color', TenantBranding::DEFAULT_ACCENT_COLOR)
                ->has('reservedNames'));

        $this->actingAs(User::factory()->support()->create())
            ->get(route('admin.tenants.create'))
            ->assertForbidden();
    }

    public function test_the_dns_target_falls_back_to_the_platform_domain(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('admin.tenants.create'))
            ->assertInertia(fn (Assert $page) => $page->where('dns.cname_target', 'platform.test'));
    }

    public function test_tenant_ids_are_suggested_from_the_name(): void
    {
        $this->assertSame('acme-blog', TenantId::suggest('Acme Blog'));
        $this->assertSame('cafe-creme-co', TenantId::suggest('  Café_Crème & Co. '));
        $this->assertSame('north-west-news', TenantId::suggest('North--West / News!'));
        $this->assertSame('', TenantId::suggest('***'));
        $this->assertSame(58, TenantId::maxLength());
        $this->assertSame(58, strlen(TenantId::suggest(str_repeat('a', 80))));
        $this->assertSame(str_repeat('a', 57), TenantId::suggest(str_repeat('a', 57).' b'));
    }

    public function test_the_details_step_accepts_a_valid_tenant_id(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => 'acme-blog-2'])
            ->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => str_repeat('a', 58)])
            ->assertSessionHasNoErrors();
    }

    public function test_a_validated_step_survives_a_fresh_visit_and_a_failed_step_does_not_replace_it(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post(route('admin.tenants.create.validate', 1), [
            'name' => 'Acme',
            'tenant_id' => 'acme-restore',
        ])->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHas(TenantWizardDraft::SESSION_KEY);

        $this->get(route('admin.tenants.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('draft.step', 2)
                ->where('draft.reached', 2)
                ->where('draft.fields.name', 'Acme')
                ->where('draft.fields.tenant_id', 'acme-restore'));

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 2), [
                'subdomain' => '',
                'custom_domain' => '',
                'primary_domain' => '',
            ])
            ->assertSessionHasErrors('primary_domain');

        $this->get(route('admin.tenants.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('draft.step', 2)
                ->where('draft.fields.tenant_id', 'acme-restore')
                ->missing('draft.fields.primary_domain'));

        $this->post(route('admin.tenants.create.validate', 2), [
            'subdomain' => 'acme-restore',
            'primary_domain' => 'subdomain',
        ])->assertSessionHasNoErrors();

        $this->get(route('admin.tenants.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('draft.step', 3)
                ->where('draft.fields.subdomain', 'acme-restore')
                ->where('draft.fields.primary_domain', 'subdomain')
                ->where('draft.fields.name', 'Acme'));

        $this->get(route('admin.tenants.index'))->assertOk();

        $this->get(route('admin.tenants.create'))
            ->assertInertia(fn (Assert $page) => $page->where('draft', null));

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_the_details_step_rejects_invalid_tenant_ids(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['', 'Acme', 'acme blog', 'acme_blog', 'acme.blog', '-acme', 'acme-', 'acme--blog', 'café', str_repeat('a', 59)] as $id) {
            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => $id])
                ->assertSessionHasErrors('tenant_id', "Tenant ID [{$id}] should be rejected.");
        }

        $this->post(route('admin.tenants.create.validate', 1), ['name' => '', 'tenant_id' => 'acme'])
            ->assertSessionHasErrors('name')
            ->assertSessionDoesntHaveErrors(['tenant_id', 'subdomain', 'admin_email', 'logo']);

        $this->post(route('admin.tenants.create.validate', 1), ['name' => '   ', 'tenant_id' => 'acme'])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_the_details_step_rejects_reserved_tenant_ids(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['admin', 'www', 'api', 'login', 'register', 'dashboard'] as $id) {
            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => $id])
                ->assertSessionHasErrors(['tenant_id' => 'This tenant ID is reserved by the platform.']);
        }
    }

    public function test_the_details_step_rejects_duplicate_tenant_ids(): void
    {
        Tenant::create(['id' => 'acme', 'name' => 'Existing']);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => 'acme'])
            ->assertSessionHasErrors(['tenant_id' => 'This tenant ID is already taken.']);
    }

    public function test_an_id_whose_database_already_exists_is_rejected_and_the_database_is_left_alone(): void
    {
        $path = database_path('tenantorphan');
        File::put($path, 'existing data');
        $this->strayDatabases[] = $path;

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 1), ['name' => 'Orphan', 'tenant_id' => 'orphan'])
            ->assertSessionHasErrors('tenant_id');

        try {
            TenantLifecycle::provision(
                ['id' => 'orphan', 'name' => 'Orphan'],
                ['orphan.platform.test'],
                ['name' => 'Owner', 'email' => 'owner@orphan.test'],
            );
            $this->fail('Provisioning over an existing database should fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        $this->assertSame('existing data', File::get($path));
        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, Domain::query()->count());
    }

    public function test_the_domain_step_accepts_a_subdomain_a_custom_domain_or_both(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'acme', 'primary_domain' => 'subdomain'])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 2), ['custom_domain' => 'blog.acme.com', 'primary_domain' => 'custom'])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 2), [
            'subdomain' => 'acme',
            'custom_domain' => 'Blog.Acme.com.',
            'primary_domain' => 'custom',
        ])->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'acme.platform.test', 'primary_domain' => 'subdomain'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_domain_step_requires_at_least_one_domain_and_an_explicit_primary(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 2), ['subdomain' => '', 'custom_domain' => '', 'primary_domain' => 'subdomain'])
            ->assertSessionHasErrors(['subdomain', 'custom_domain']);

        $this->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'acme', 'custom_domain' => 'blog.acme.com'])
            ->assertSessionHasErrors(['primary_domain' => 'Choose which domain is primary.']);

        $this->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'acme', 'primary_domain' => 'custom'])
            ->assertSessionHasErrors('custom_domain')
            ->assertSessionDoesntHaveErrors('subdomain');

        $this->post(route('admin.tenants.create.validate', 2), ['custom_domain' => 'blog.acme.com', 'primary_domain' => 'subdomain'])
            ->assertSessionHasErrors('subdomain')
            ->assertSessionDoesntHaveErrors('custom_domain');

        $this->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'acme', 'primary_domain' => 'other'])
            ->assertSessionHasErrors('primary_domain');
    }

    public function test_the_domain_step_validates_hostname_format(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['-acme', 'acme-', 'ac_me', 'ac me', 'acme.blog.x', str_repeat('a', 64)] as $subdomain) {
            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.create.validate', 2), ['subdomain' => $subdomain, 'primary_domain' => 'subdomain'])
                ->assertSessionHasErrors('subdomain', "Subdomain [{$subdomain}] should be rejected.");
        }

        foreach (['not a domain', 'acme', '10.0.0.1', 'http://acme.com', 'acme..com'] as $custom) {
            $this->post(route('admin.tenants.create.validate', 2), ['custom_domain' => $custom, 'primary_domain' => 'custom'])
                ->assertSessionHasErrors('custom_domain', "Custom domain [{$custom}] should be rejected.");
        }
    }

    public function test_the_domain_step_rejects_central_and_reserved_domains(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['www', 'admin', 'api', 'login'] as $label) {
            $this->from(route('admin.tenants.create'))
                ->post(route('admin.tenants.create.validate', 2), ['subdomain' => $label, 'primary_domain' => 'subdomain'])
                ->assertSessionHasErrors('subdomain');
        }

        foreach (['localhost', 'blogs.test', 'platform.test', 'www.blogs.test', 'admin.localhost'] as $custom) {
            $this->post(route('admin.tenants.create.validate', 2), ['custom_domain' => $custom, 'primary_domain' => 'custom'])
                ->assertSessionHasErrors('custom_domain', "Custom domain [{$custom}] should be rejected.");
        }
    }

    public function test_the_domain_step_rejects_taken_and_duplicate_domains(): void
    {
        $existing = Tenant::create(['name' => 'Existing']);
        $existing->createDomain('taken.platform.test');
        $existing->createDomain('blog.taken.com');

        $this->actingAs(User::factory()->superAdmin()->create());

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 2), ['subdomain' => 'TAKEN', 'primary_domain' => 'subdomain'])
            ->assertSessionHasErrors(['subdomain' => 'The address taken.platform.test has already been taken.']);

        $this->post(route('admin.tenants.create.validate', 2), ['custom_domain' => 'BLOG.taken.com.', 'primary_domain' => 'custom'])
            ->assertSessionHasErrors('custom_domain');

        $this->post(route('admin.tenants.create.validate', 2), [
            'subdomain' => 'acme',
            'custom_domain' => 'acme.platform.test',
            'primary_domain' => 'subdomain',
        ])->assertSessionHasErrors('custom_domain');
    }

    public function test_the_admin_and_branding_steps_validate_their_own_fields(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 3), [
                'admin_name' => 'Owner',
                'admin_email' => 'not-an-email',
            ])
            ->assertSessionHasErrors(['admin_email'])
            ->assertSessionDoesntHaveErrors(['name', 'tenant_id', 'subdomain']);

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 3), [
                'admin_name' => '   ',
                'admin_email' => '   ',
            ])
            ->assertSessionHasErrors(['admin_name', 'admin_email']);

        $this->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.create.validate', 3), [
                'admin_name' => '',
                'admin_email' => 'owner@acme.test',
            ])
            ->assertSessionHasErrors('admin_name')
            ->assertSessionDoesntHaveErrors('admin_email');

        $this->post(route('admin.tenants.create.validate', 3), ['admin_name' => 'Owner', 'admin_email' => 'owner@acme.test'])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 4), [])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.tenants.create.validate', 4), [
            'brand_color' => 'red',
            'accent_color' => '#12345',
            'logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors(['brand_color', 'accent_color', 'logo']);

        $this->post(route('admin.tenants.create.validate', 4), [
            'logo' => UploadedFile::fake()->image('huge.png', 5000, 10),
        ])->assertSessionHasErrors('logo');

        $this->post(route('admin.tenants.create.validate', 5), [])->assertNotFound();

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_completing_the_wizard_creates_the_tenant_with_the_chosen_id_domains_and_admin(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.store'), $this->payload([
                'tenant_id' => 'acme-blog',
                'subdomain' => ' Acme ',
                'custom_domain' => 'Blog.Acme.com',
                'primary_domain' => 'custom',
                'app_name' => 'Acme Journal',
                'brand_color' => '#123456',
                'accent_color' => '#ABCDEF',
            ]))
            ->assertRedirect(route('admin.tenants.show', 'acme-blog'))
            ->assertSessionHas('success', 'Tenant created. owner@acme.test can sign in at blog.acme.com/login with the generated password from the first admin credentials card.');

        $tenant = Tenant::query()->sole();

        $this->assertSame('acme-blog', $tenant->id);
        $this->assertSame('tenantacme-blog', $tenant->database()->getName());
        $this->assertSame('Acme', $tenant->name);
        $this->assertSame('Acme Journal', $tenant->app_name);
        $this->assertSame('#123456', $tenant->brand_color);
        $this->assertSame('#abcdef', $tenant->accent_color);
        $this->assertTrue($tenant->isActive());
        $this->assertSame('blog.acme.com', $tenant->primaryDomainName());
        $this->assertEqualsCanonicalizing(
            ['blog.acme.com' => true, 'acme.platform.test' => false],
            $tenant->domains()->pluck('is_primary', 'domain')->map(fn ($primary) => (bool) $primary)->all(),
        );
        $this->assertTrue($tenant->database()->manager()->databaseExists('tenantacme-blog'));
        $this->assertStringStartsWith('branding/', $tenant->logo);

        $tenant->run(function () {
            $admin = Writer::query()->sole();
            $this->assertSame('Acme Owner', $admin->name);
            $this->assertSame('owner@acme.test', $admin->email);
            $this->assertSame(TenantUserRole::Admin, $admin->role);
        });

        $this->assertFalse(Schema::hasTable('posts'));

        $log = AuditLog::query()->where('action', 'tenant.created')->where('tenant_id', 'acme-blog')->sole();
        $this->assertSame(['blog.acme.com', 'acme.platform.test'], $log->metadata['domains']);
        $this->assertSame('blog.acme.com', $log->metadata['primary_domain']);
        $this->assertSame($superAdmin->id, $log->actor_id);
    }

    public function test_a_subdomain_only_tenant_without_branding_uses_the_defaults(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.store'), $this->payload([
                'app_name' => '',
                'brand_color' => '',
                'accent_color' => '',
                'logo' => null,
            ]))
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('success', 'Tenant created. owner@acme.test can sign in at acme.platform.test/login with the generated password from the first admin credentials card.');

        $tenant = Tenant::query()->sole();

        $this->assertSame(['acme.platform.test'], $tenant->domains()->pluck('domain')->all());
        $this->assertNull($tenant->logo);
        $this->assertNull($tenant->app_name);
        $this->assertNull($tenant->brand_color);
        $this->assertNull($tenant->accent_color);

        $this->get('http://acme.platform.test/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('branding.name', 'Acme')
                ->where('branding.color', TenantBranding::DEFAULT_COLOR)
                ->where('branding.accent_color', TenantBranding::DEFAULT_ACCENT_COLOR)
                ->where('branding.logo_url', null));
    }

    public function test_the_app_name_is_shown_on_the_blog_instead_of_the_tenant_name(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.store'), $this->payload(['app_name' => 'Acme Journal']))
            ->assertRedirect(route('admin.tenants.show', 'acme'));

        $this->get('http://acme.platform.test/')
            ->assertInertia(fn (Assert $page) => $page->where('branding.name', 'Acme Journal'));
    }

    public function test_store_revalidates_every_step(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.store'), $this->payload([
                'tenant_id' => 'Bad ID',
                'primary_domain' => '',
                'admin_email' => '',
            ]))
            ->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHasErrors(['tenant_id', 'primary_domain', 'admin_email']);

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_store_rejects_a_duplicate_tenant_id_without_treating_the_domain_as_taken(): void
    {
        Tenant::create(['id' => 'acme', 'name' => 'Existing']);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.store'), $this->payload([
                'tenant_id' => 'acme',
                'subdomain' => 'other-blog',
            ]))
            ->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHasErrors(['tenant_id' => 'This tenant ID is already taken.'])
            ->assertSessionDoesntHaveErrors(['subdomain', 'custom_domain', 'admin_email']);

        $this->assertSame(1, Tenant::query()->count());
        $this->assertFalse(Domain::query()->where('domain', 'other-blog.platform.test')->exists());
    }

    public function test_store_rejects_an_overlong_tenant_id_and_a_blank_admin_when_the_client_is_bypassed(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.store'), $this->payload([
                'tenant_id' => str_repeat('a', 59),
                'admin_name' => '',
                'admin_email' => 'not-an-email',
            ]))
            ->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHasErrors(['tenant_id', 'admin_name', 'admin_email']);

        $this->assertSame(0, Tenant::query()->count());
        $this->assertFileDoesNotExist(database_path('tenant'.str_repeat('a', 59)));
    }

    public function test_the_new_tenant_admin_can_sign_in_on_the_primary_domain(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->post(route('admin.tenants.store'), $this->payload())
            ->assertRedirect(route('admin.tenants.show', 'acme'));

        $password = TenantOwner::credential(Tenant::query()->findOrFail('acme'))->password;

        $this->post('http://acme.platform.test/login', [
            'email' => 'owner@acme.test',
            'password' => $password,
        ])->assertRedirect('http://acme.platform.test/admin');

        $this->assertAuthenticated('writer');
    }

    public function test_a_failed_provisioning_keeps_the_tenant_for_retry(): void
    {
        Writer::creating(fn () => throw new RuntimeException('password leaked Secret-Password-123'));

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.create'))
            ->post(route('admin.tenants.store'), $this->payload())
            ->assertRedirect(route('admin.tenants.show', 'acme'))
            ->assertSessionHas('error');

        $tenant = Tenant::query()->findOrFail('acme');
        $this->assertTrue($tenant->isFailed());
        $this->assertTrue($tenant->provisioning_owns_database);
        $this->assertSame(1, Domain::query()->count());
        $this->assertFileExists(database_path('tenantacme'));
        $this->assertSame(0, TenantOwnerCredential::query()->count());
        $this->assertFalse(AuditLog::query()->where('action', 'tenant.created')->exists());
        $this->assertStringNotContainsString('Secret-Password-123', (string) $tenant->provisioning_error);
        $this->assertStringNotContainsString('Secret-Password-123', serialize(session()->all()));
    }

    public function test_the_tenant_id_cannot_be_changed_after_creation(): void
    {
        $tenant = Tenant::create(['id' => 'acme', 'name' => 'Acme']);

        try {
            $tenant->id = 'renamed';
            $tenant->save();
            $this->fail('Changing the tenant ID should throw.');
        } catch (LogicException) {
        }

        $this->assertTrue(Tenant::query()->whereKey('acme')->exists());
        $this->assertFalse(Tenant::query()->whereKey('renamed')->exists());

        $this->actingAs(User::factory()->superAdmin()->create())
            ->put(route('admin.tenants.update', 'acme'), ['name' => 'Acme Renamed', 'id' => 'renamed', 'tenant_id' => 'renamed'])
            ->assertRedirect(route('admin.tenants.show', 'acme'));

        $this->assertSame('Acme Renamed', Tenant::query()->findOrFail('acme')->name);
        $this->assertSame(1, Tenant::query()->count());
    }

    public function test_tenants_created_without_an_id_still_get_a_uuid(): void
    {
        $tenant = TenantLifecycle::provision(
            ['name' => 'Legacy', 'brand_color' => '#112233'],
            ['legacy.platform.test'],
            ['name' => 'Owner', 'email' => 'owner@legacy.test'],
        );

        $this->assertTrue(Str::isUuid($tenant->id));
        $this->assertSame('tenant'.$tenant->id, $tenant->database()->getName());
        $this->assertTrue($tenant->database()->manager()->databaseExists('tenant'.$tenant->id));

        $tenant->update(['name' => 'Legacy Renamed']);
        $this->assertSame('Legacy Renamed', $tenant->fresh()->name);
    }

    public function test_reserved_labels_are_also_rejected_when_adding_domains_later(): void
    {
        $tenant = Tenant::create(['id' => 'acme', 'name' => 'Acme']);
        $tenant->createDomain('acme.platform.test');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->from(route('admin.tenants.edit', 'acme'))
            ->post(route('admin.tenants.domains.store', 'acme'), ['domain' => 'admin.platform.test'])
            ->assertSessionHasErrors('domain');

        $this->post(route('admin.tenants.domains.store', 'acme'), ['domain' => 'news.acme.com'])
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['acme.platform.test', 'news.acme.com'], $tenant->domains()->pluck('domain')->all());
    }

    public function test_support_cannot_create_tenants(): void
    {
        $support = User::factory()->support()->create();

        $this->actingAs($support)
            ->post(route('admin.tenants.create.validate', 1), ['name' => 'Acme', 'tenant_id' => 'acme'])
            ->assertForbidden();

        $this->actingAs($support)
            ->post(route('admin.tenants.store'), $this->payload())
            ->assertForbidden();

        $this->assertSame(0, Tenant::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_filter([
            'name' => 'Acme',
            'tenant_id' => 'acme',
            'subdomain' => 'acme',
            'primary_domain' => 'subdomain',
            'admin_name' => 'Acme Owner',
            'admin_email' => 'Owner@Acme.test',
            'brand_color' => '#1d4ed8',
            'logo' => UploadedFile::fake()->image('logo.png'),
            ...$overrides,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * @return array<int, string>
     */
    private function tenantDatabaseFiles(): array
    {
        $files = glob(database_path('tenant*')) ?: [];
        sort($files);

        return $files;
    }
}
