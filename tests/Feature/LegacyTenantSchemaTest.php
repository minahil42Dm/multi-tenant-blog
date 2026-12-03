<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Writer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Tests\TestCase;

class LegacyTenantSchemaTest extends TestCase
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

    public function test_a_tenant_without_is_owner_can_be_listed_opened_and_refused_for_impersonation(): void
    {
        $tenant = Tenant::create(['name' => 'Pine news']);
        $tenant->createDomain('pine.localhost');
        $admin = $tenant->run(function () {
            $writer = new Writer;
            $writer->forceFill([
                'name' => 'Pine Admin',
                'email' => 'admin@pine.localhost',
                'password' => 'password',
                'role' => TenantUserRole::Admin,
            ])->save();

            Schema::table('users', function ($table): void {
                $table->dropColumn('is_owner');
            });

            return $writer;
        });

        $tenant->run(fn () => $this->assertFalse(Schema::hasColumn('users', 'is_owner')));

        $super = User::factory()->superAdmin()->create();

        $this->actingAs($super)
            ->get(route('admin.tenants.index'))
            ->assertOk();

        $this->actingAs($super)
            ->get(route('admin.tenants.show', $tenant))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tenant.name', 'Pine news'));

        $this->actingAs($super)
            ->get(route('admin.tenants.writers.index', $tenant))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('writers.0.email', 'admin@pine.localhost')
                ->where('writers.0.is_owner', false)
                ->where('writers.0.can_impersonate', false));

        $this->actingAs($super)
            ->post(route('admin.tenants.writers.impersonate', [$tenant, $admin->id]))
            ->assertForbidden();

        $this->assertSame(0, ImpersonationToken::query()->count());

        $this->actingAs($admin, 'writer')
            ->get('http://pine.localhost/admin')
            ->assertOk();

        $this->actingAs($admin, 'writer')
            ->get('http://pine.localhost/admin/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('users.0.is_owner', false));
    }
}
