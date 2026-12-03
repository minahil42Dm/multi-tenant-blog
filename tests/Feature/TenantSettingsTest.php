<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Writer;
use App\Support\TenantBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantSettingsTest extends TestCase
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

    public function test_a_tenant_admin_can_change_the_blog_presentation_without_changing_central_only_fields(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $other = $this->createTenant('beta.localhost', 'Beta');
        $admin = $this->writer($tenant, 'admin@alpha.test', TenantUserRole::Admin);
        $tenant->forceFill([
            'support_email' => 'help@alpha.test',
            'sidebar_tagline' => 'Keep this',
            'app_name' => 'Old name',
        ])->save();
        $other->forceFill(['app_name' => 'Beta Journal', 'brand_color' => '#010101'])->save();

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/admin/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Writer/Admin/Settings')
                ->where('settings.app_name', 'Old name')
                ->where('settings.brand_color', TenantBranding::DEFAULT_COLOR));

        Storage::fake('public');

        $this->actingAs($admin, 'writer')
            ->post('http://alpha.localhost/admin/settings', [
                'app_name' => 'Alpha Journal',
                'brand_color' => '#112233',
                'accent_color' => '#445566',
                'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $tenant->refresh();
        $other->refresh();

        $this->assertSame('Alpha', $tenant->name);
        $this->assertSame('Alpha Journal', $tenant->app_name);
        $this->assertSame('#112233', $tenant->brand_color);
        $this->assertSame('#445566', $tenant->accent_color);
        $this->assertSame('help@alpha.test', $tenant->support_email);
        $this->assertSame('Keep this', $tenant->sidebar_tagline);
        $this->assertTrue(TenantBranding::isTenantAsset($tenant->logo, (string) $tenant->id));
        $this->assertSame('Beta Journal', $other->app_name);
        $this->assertSame('#010101', $other->brand_color);

        $log = AuditLog::query()->where('action', 'tenant.settings_updated')->sole();
        $this->assertNull($log->actor_id);
        $this->assertSame($admin->id, $log->metadata['tenant_user_id']);

        $this->actingAs($admin, 'writer')
            ->post('http://alpha.localhost/admin/settings', [
                'app_name' => '',
                'brand_color' => '#112233',
                'accent_color' => '#445566',
            ])
            ->assertRedirect();

        $this->assertNull($tenant->refresh()->app_name);
    }

    public function test_a_tenant_user_cannot_open_or_change_settings(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->writer($tenant, 'ada@alpha.test', TenantUserRole::Writer);

        $this->actingAs($writer, 'writer')
            ->get('http://alpha.localhost/admin/settings')
            ->assertForbidden();

        $this->actingAs($writer, 'writer')
            ->post('http://alpha.localhost/admin/settings', [
                'app_name' => 'Taken',
                'brand_color' => '#000000',
                'accent_color' => '#ffffff',
            ])
            ->assertForbidden();

        $this->assertNull($tenant->refresh()->app_name);
        $this->assertSame(0, AuditLog::query()->where('action', 'tenant.settings_updated')->count());
    }

    private function createTenant(string $domain, string $name): Tenant
    {
        $tenant = Tenant::create(['name' => $name]);
        $tenant->createDomain($domain);

        return $tenant;
    }

    private function writer(Tenant $tenant, string $email, TenantUserRole $role): Writer
    {
        return $tenant->run(function () use ($email, $role) {
            $writer = new Writer;
            $writer->forceFill([
                'name' => 'User',
                'email' => $email,
                'password' => 'password',
                'role' => $role,
            ])->save();

            return $writer;
        });
    }
}
