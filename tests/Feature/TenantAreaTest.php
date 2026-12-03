<?php

namespace Tests\Feature;

use App\Enums\TenantUserRole;
use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\ContactNote;
use App\Models\Post;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\Writer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantAreaTest extends TestCase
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
            Tenant::query()->get()->each(function (Tenant $tenant) {
                $id = $tenant->id;
                $tenant->delete();
                File::deleteDirectory(storage_path('tenant'.$id));
            });
        }

        parent::tearDown();
    }

    public function test_login_sends_each_role_to_its_own_area_and_logout_returns_to_login(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $admin = $this->makeUser($tenant, 'admin@alpha.test', TenantUserRole::Admin);
        $user = $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);

        $this->post('http://alpha.localhost/login', [
            'email' => 'admin@alpha.test',
            'password' => 'password',
            'role' => 'writer',
        ])->assertRedirect('http://alpha.localhost/admin');

        $this->assertAuthenticatedAs($admin, 'writer');

        $this->post('http://alpha.localhost/logout')
            ->assertRedirect(route('writer.login', absolute: false));

        $this->assertGuest('writer');

        $this->post('http://alpha.localhost/login', [
            'email' => 'ada@alpha.test',
            'password' => 'password',
        ])->assertRedirect('http://alpha.localhost/app');

        $this->assertAuthenticatedAs($user, 'writer');

        $this->post('http://alpha.localhost/logout')->assertRedirect(route('writer.login', absolute: false));
        $this->assertGuest('writer');
    }

    public function test_guests_are_sent_to_the_tenant_login_page(): void
    {
        $this->createTenant('alpha.localhost', 'Alpha');

        $this->get('http://alpha.localhost/admin')->assertRedirect(route('writer.login', absolute: false));
        $this->get('http://alpha.localhost/app')->assertRedirect(route('writer.login', absolute: false));
        $this->get('http://alpha.localhost/admin/users')->assertRedirect(route('writer.login', absolute: false));
    }

    public function test_each_role_can_open_only_its_own_dashboard_and_direct_urls_stay_forbidden(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $admin = $this->makeUser($tenant, 'admin@alpha.test', TenantUserRole::Admin);
        $user = $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Writer/Admin/Dashboard')
                ->where('stats.users', 2)
                ->where('stats.admins', 1)
                ->where('auth.area', 'tenant.admin'));

        $this->actingAs($admin, 'writer')->get('http://alpha.localhost/app')->assertForbidden();
        $this->actingAs($admin, 'writer')->get('http://alpha.localhost/app/posts')->assertForbidden();

        $this->actingAs($user, 'writer')
            ->get('http://alpha.localhost/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Writer/App/Dashboard')
                ->where('profile.email', 'ada@alpha.test')
                ->where('auth.area', 'tenant.app'));

        $this->actingAs($user, 'writer')->get('http://alpha.localhost/admin')->assertForbidden();
        $this->actingAs($user, 'writer')->get('http://alpha.localhost/admin/users')->assertForbidden();
        $this->actingAs($user, 'writer')->get('http://alpha.localhost/admin/posts')->assertForbidden();
        $this->actingAs($user, 'writer')->get('http://alpha.localhost/admin/profile')->assertForbidden();
        $this->actingAs($admin, 'writer')->get('http://alpha.localhost/app/profile')->assertForbidden();
        $this->actingAs($admin, 'writer')->get('http://alpha.localhost/admin/profile')->assertOk();

        $this->actingAs($user, 'writer')
            ->put('http://alpha.localhost/app/profile', [
                'name' => 'Ada Renamed',
                'email' => 'stolen@alpha.test',
                'role' => 'admin',
            ])
            ->assertRedirect();

        $tenant->run(function () use ($user) {
            $fresh = $user->fresh();
            $this->assertSame('Ada Renamed', $fresh->name);
            $this->assertSame('ada@alpha.test', $fresh->email);
            $this->assertSame(TenantUserRole::Writer, $fresh->role);
        });
        $this->actingAs($user, 'writer')
            ->post('http://alpha.localhost/admin/users', [
                'name' => 'New',
                'email' => 'new@alpha.test',
                'role' => 'admin',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertForbidden();
    }

    public function test_a_user_sees_only_their_records_and_records_shared_with_them(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $owner = $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);
        $other = $this->makeUser($tenant, 'other@alpha.test', TenantUserRole::Writer);

        [$own, $private, $shared] = $tenant->run(function () use ($owner, $other) {
            $own = Post::forceCreate([
                'user_id' => $owner->id,
                'title' => 'Mine',
                'slug' => 'mine',
                'body' => 'Mine',
                'status' => 'draft',
            ]);
            Post::forceCreate([
                'user_id' => $other->id,
                'title' => 'Theirs',
                'slug' => 'theirs',
                'body' => 'Theirs',
                'status' => 'draft',
            ]);
            $private = new Contact;
            $private->forceFill(['owner_id' => $other->id, 'name' => 'Private'])->save();
            $shared = new Contact;
            $shared->forceFill(['owner_id' => $other->id, 'name' => 'Shared'])->save();
            $shared->sharedWith()->attach($owner->id);

            return [$own, $private, $shared];
        });

        $this->actingAs($owner, 'writer')
            ->get('http://alpha.localhost/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.posts', 1)
                ->where('stats.drafts', 1)
                ->where('stats.contacts', 1)
                ->where('stats.shared_contacts', 1));

        $this->actingAs($owner, 'writer')
            ->get('http://alpha.localhost/app/posts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('posts', 1)
                ->where('posts.0.title', 'Mine'));

        $this->actingAs($owner, 'writer')
            ->get('http://alpha.localhost/app/posts/'.$own->id)
            ->assertOk();

        $this->actingAs($owner, 'writer')
            ->get('http://alpha.localhost/app/contacts/'.$shared->id)
            ->assertOk();

        $this->actingAs($owner, 'writer')
            ->get('http://alpha.localhost/app/contacts/'.$private->id)
            ->assertForbidden();

        $this->get('http://alpha.localhost/posts/mine')->assertNotFound();
    }

    public function test_an_admin_sees_tenant_wide_records_and_cannot_reach_another_tenant(): void
    {
        $alpha = $this->createTenant('alpha.localhost', 'Alpha');
        $beta = $this->createTenant('beta.localhost', 'Beta');
        $admin = $this->makeUser($alpha, 'admin@alpha.test', TenantUserRole::Admin);
        $writer = $this->makeUser($alpha, 'ada@alpha.test', TenantUserRole::Writer);

        $post = $alpha->run(fn () => Post::forceCreate([
            'user_id' => $writer->id,
            'title' => 'Writer draft',
            'slug' => 'writer-draft',
            'body' => 'Draft',
            'status' => 'draft',
        ]));

        $betaPost = $beta->run(function () {
            $author = new Writer;
            $author->forceFill([
                'name' => 'Beta',
                'email' => 'beta@beta.test',
                'password' => 'password',
                'role' => TenantUserRole::Writer,
            ])->save();

            return Post::forceCreate([
                'user_id' => $author->id,
                'title' => 'Beta only',
                'slug' => 'beta-only',
                'body' => 'Beta',
                'status' => 'draft',
            ]);
        });

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/admin/posts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('posts', 1)->where('posts.0.title', 'Writer draft'));

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/admin/posts/'.$post->id)
            ->assertOk();

        $this->actingAs($admin, 'writer')
            ->get('http://beta.localhost/admin/posts/'.$betaPost->id)
            ->assertForbidden();
    }

    public function test_a_suspended_tenant_blocks_both_areas_and_the_public_blog_stays_available_when_active(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $writer = $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);
        $tenant->run(fn () => Post::forceCreate([
            'user_id' => $writer->id,
            'title' => 'Public',
            'slug' => 'public-story',
            'body' => 'Visible',
            'status' => 'published',
            'published_at' => now()->subMinute(),
        ]));

        $this->get('http://alpha.localhost/posts/public-story')->assertOk();

        $tenant->suspend();

        $this->get('http://alpha.localhost/admin')->assertStatus(503)->assertInertia(fn (Assert $page) => $page->component('Blog/Suspended'));
        $this->get('http://alpha.localhost/app')->assertStatus(503)->assertInertia(fn (Assert $page) => $page->component('Blog/Suspended'));
        $this->get('http://alpha.localhost/posts/public-story')->assertStatus(503)->assertInertia(fn (Assert $page) => $page->component('Blog/Suspended'));
    }

    public function test_a_writer_cannot_be_sent_into_the_admin_area_by_an_intended_url_or_a_forged_role(): void
    {
        $tenant = $this->createTenant('pine.localhost', 'Pine');
        $writer = $this->makeUser($tenant, 'writer@pine.localhost', TenantUserRole::Writer);

        $this->get('http://pine.localhost/admin')->assertRedirect(route('writer.login', absolute: false));

        $this->post('http://pine.localhost/login', [
            'email' => 'writer@pine.localhost',
            'password' => 'password',
            'role' => 'admin',
        ])->assertRedirect('http://pine.localhost/app');

        $this->assertAuthenticatedAs($writer, 'writer');

        $this->get('http://pine.localhost/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Writer/App/Dashboard')
                ->where('auth.user.role', 'writer')
                ->where('auth.user.email', 'writer@pine.localhost')
                ->where('auth.area', 'tenant.app')
                ->where('impersonation', null));

        $this->get('http://pine.localhost/admin')->assertForbidden();
        $this->get('http://pine.localhost/admin/users')->assertForbidden();
        $this->get('http://pine.localhost/login')->assertRedirect('http://pine.localhost/app');
    }

    public function test_intended_urls_cannot_leave_the_current_host_or_the_other_role_area(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $this->makeUser($tenant, 'admin@alpha.test', TenantUserRole::Admin);
        $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);

        $this->withSession(['url.intended' => 'http://evil.test/app'])
            ->post('http://alpha.localhost/login', [
                'email' => 'ada@alpha.test',
                'password' => 'password',
            ])->assertRedirect('http://alpha.localhost/app');

        $this->post('http://alpha.localhost/logout')->assertRedirect(route('writer.login', absolute: false));

        $this->withSession(['url.intended' => 'http://alpha.localhost/admin'])
            ->post('http://alpha.localhost/login', [
                'email' => 'ada@alpha.test',
                'password' => 'password',
            ])->assertRedirect('http://alpha.localhost/app');

        $this->post('http://alpha.localhost/logout')->assertRedirect(route('writer.login', absolute: false));

        $this->withSession(['url.intended' => 'http://evil.test/admin'])
            ->post('http://alpha.localhost/login', [
                'email' => 'admin@alpha.test',
                'password' => 'password',
            ])->assertRedirect('http://alpha.localhost/admin');

        $this->post('http://alpha.localhost/logout')->assertRedirect(route('writer.login', absolute: false));

        $this->withSession(['url.intended' => 'http://alpha.localhost/app/posts'])
            ->post('http://alpha.localhost/login', [
                'email' => 'admin@alpha.test',
                'password' => 'password',
            ])->assertRedirect('http://alpha.localhost/admin');

        $this->post('http://alpha.localhost/logout')->assertRedirect(route('writer.login', absolute: false));

        $this->withSession(['url.intended' => 'http://alpha.localhost/admin/posts?status=draft'])
            ->post('http://alpha.localhost/login', [
                'email' => 'admin@alpha.test',
                'password' => 'password',
            ])->assertRedirect('http://alpha.localhost/admin/posts?status=draft');
    }

    public function test_the_stored_role_is_used_again_on_the_next_request(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $admin = $this->makeUser($tenant, 'admin@alpha.test', TenantUserRole::Admin);

        $this->actingAs($admin, 'writer')->get('http://alpha.localhost/admin')->assertOk();

        $tenant->run(fn () => $admin->fresh()->forceFill(['role' => TenantUserRole::Writer])->save());

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/admin')
            ->assertForbidden();

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.role', 'writer')
                ->where('auth.area', 'tenant.app')
                ->where('impersonation', null));

        $this->actingAs($admin, 'writer')
            ->get('http://alpha.localhost/login')
            ->assertRedirect('http://alpha.localhost/app');
    }

    public function test_every_route_in_one_area_rejects_the_other_role(): void
    {
        $tenant = $this->createTenant('alpha.localhost', 'Alpha');
        $admin = $this->makeUser($tenant, 'admin@alpha.test', TenantUserRole::Admin);
        $user = $this->makeUser($tenant, 'ada@alpha.test', TenantUserRole::Writer);
        $ids = $this->records($tenant, $user);

        $routes = collect(Route::getRoutes())->filter(fn ($route) => is_string($route->getName())
            && (str_starts_with($route->getName(), 'tenant.admin.') || str_starts_with($route->getName(), 'tenant.app.')));

        $this->assertGreaterThan(0, $routes->count());

        foreach ($routes as $route) {
            $name = $route->getName();
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:writer', $middleware, $name);
            $this->assertContains(
                str_starts_with($name, 'tenant.admin.') ? 'tenant.admin' : 'tenant.user',
                $middleware,
                $name,
            );

            $uri = $route->uri();

            foreach ($ids as $key => $id) {
                $uri = str_replace('{'.$key.'}', (string) $id, $uri);
            }

            $this->assertStringNotContainsString('{', $uri, $name);

            $method = collect($route->methods())->first(fn (string $verb) => $verb !== 'HEAD');
            $response = $this->actingAs(str_starts_with($name, 'tenant.admin.') ? $user : $admin, 'writer')
                ->call($method, 'http://alpha.localhost/'.$uri);

            $this->assertSame(403, $response->getStatusCode(), $method.' '.$name);
        }
    }

    /**
     * @return array<string, int>
     */
    private function records(Tenant $tenant, Writer $owner): array
    {
        return $tenant->run(function () use ($owner) {
            $post = Post::forceCreate([
                'user_id' => $owner->id,
                'title' => 'Mine',
                'slug' => 'mine',
                'body' => 'Body',
                'status' => 'draft',
            ]);
            $contact = new Contact;
            $contact->forceFill(['owner_id' => $owner->id, 'name' => 'Ada'])->save();
            $tag = Tag::query()->create(['name' => 'Lead']);
            $note = new ContactNote;
            $note->forceFill([
                'contact_id' => $contact->id,
                'user_id' => $owner->id,
                'body' => 'Note',
            ])->save();
            $import = new ContactImport;
            $import->forceFill([
                'user_id' => $owner->id,
                'status' => 'completed',
                'original_filename' => 'contacts.csv',
                'path' => 'imports/contacts.csv',
            ])->save();

            return [
                'post' => $post->id,
                'contact' => $contact->id,
                'tag' => $tag->id,
                'note' => $note->id,
                'import' => $import->id,
                'writer' => $owner->id,
            ];
        });
    }

    private function createTenant(string $domain, string $name): Tenant
    {
        $tenant = Tenant::create(['name' => $name]);
        $tenant->createDomain($domain);

        return $tenant;
    }

    private function makeUser(Tenant $tenant, string $email, TenantUserRole $role): Writer
    {
        return $tenant->run(function () use ($email, $role) {
            $writer = new Writer;
            $writer->forceFill([
                'name' => $role === TenantUserRole::Admin ? 'Admin' : 'Writer',
                'email' => $email,
                'password' => 'password',
                'role' => $role,
            ])->save();

            return $writer;
        });
    }
}
