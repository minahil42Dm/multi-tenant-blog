<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\UseWriterGuard;
use App\Listeners\SyncHerdSites;
use App\Support\TenantLifecycle;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Queue;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Stancl\JobPipeline\JobPipeline;
use Stancl\Tenancy\Controllers\TenantAssetsController;
use Stancl\Tenancy\Events;
use Stancl\Tenancy\Jobs;
use Stancl\Tenancy\Listeners;
use Stancl\Tenancy\Middleware;

class TenancyServiceProvider extends ServiceProvider
{
    // By default, no namespace is used to support the callable array syntax.
    public static string $controllerNamespace = '';

    public function events()
    {
        return [
            // Tenant events
            Events\CreatingTenant::class => [],
            Events\TenantCreated::class => [
                function (Events\TenantCreated $event) {
                    // Queued provisioning creates the database in ProvisionTenantJob instead,
                    // so this request does not block and the pipeline does not run twice.
                    if (TenantLifecycle::pipelineDeferred()) {
                        return;
                    }

                    JobPipeline::make([
                        Jobs\CreateDatabase::class,
                        Jobs\MigrateDatabase::class,
                    ])->send(function (Events\TenantCreated $event) {
                        return $event->tenant;
                    })->shouldBeQueued(false)->toListener()($event);
                },
            ],
            Events\SavingTenant::class => [],
            Events\TenantSaved::class => [],
            Events\UpdatingTenant::class => [],
            Events\TenantUpdated::class => [],
            Events\DeletingTenant::class => [
                [SyncHerdSites::class, 'unlinkTenantDomains'],
            ],
            Events\TenantDeleted::class => [
                JobPipeline::make([
                    Jobs\DeleteDatabase::class,
                ])->send(function (Events\TenantDeleted $event) {
                    return $event->tenant;
                })->shouldBeQueued(false), // `false` by default, but you probably want to make this `true` for production.
            ],

            // Domain events
            Events\CreatingDomain::class => [],
            Events\DomainCreated::class => [
                [SyncHerdSites::class, 'linkDomain'],
            ],
            Events\SavingDomain::class => [],
            Events\DomainSaved::class => [],
            Events\UpdatingDomain::class => [],
            Events\DomainUpdated::class => [],
            Events\DeletingDomain::class => [],
            Events\DomainDeleted::class => [
                [SyncHerdSites::class, 'unlinkDomain'],
            ],

            // Database events
            Events\DatabaseCreated::class => [],
            Events\DatabaseMigrated::class => [],
            Events\DatabaseSeeded::class => [],
            Events\DatabaseRolledBack::class => [],
            Events\DatabaseDeleted::class => [],

            // Tenancy events
            Events\InitializingTenancy::class => [],
            Events\TenancyInitialized::class => [
                Listeners\BootstrapTenancy::class,
            ],

            Events\EndingTenancy::class => [],
            Events\TenancyEnded::class => [
                Listeners\RevertToCentralContext::class,
            ],

            Events\BootstrappingTenancy::class => [],
            Events\TenancyBootstrapped::class => [],
            Events\RevertingToCentralContext::class => [],
            Events\RevertedToCentralContext::class => [],

            // Resource syncing
            Events\SyncedResourceSaved::class => [
                Listeners\UpdateSyncedResource::class,
            ],

            // Fired only when a synced resource is changed in a different DB than the origin DB (to avoid infinite loops)
            Events\SyncedResourceChangedInForeignDatabase::class => [],
        ];
    }

    public function register()
    {
        //
    }

    public function boot()
    {
        $this->bootEvents();
        $this->mapRoutes();
        $this->protectTenantAssets();
        $this->makeTenancyMiddlewareHighestPriority();
        $this->registerTenantQueuePayload();

        $centralGuard = config('auth.defaults.guard');

        $this->app->terminating(function () use ($centralGuard) {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            Auth::shouldUse($centralGuard);
        });
    }

    protected function registerTenantQueuePayload(): void
    {
        Queue::createPayloadUsing(function (?string $connection = null) {
            if (! tenancy()->initialized) {
                return [];
            }

            if ($connection !== null && config("queue.connections.{$connection}.central")) {
                return [];
            }

            return [
                'tenant_id' => tenant()->getTenantKey(),
            ];
        });
    }

    protected function bootEvents()
    {
        foreach ($this->events() as $event => $listeners) {
            foreach ($listeners as $listener) {
                if ($listener instanceof JobPipeline) {
                    $listener = $listener->toListener();
                }

                Event::listen($event, $listener);
            }
        }
    }

    protected function mapRoutes()
    {
        $this->app->booted(function () {
            if (file_exists(base_path('routes/tenant.php'))) {
                Route::namespace(static::$controllerNamespace)
                    ->group(base_path('routes/tenant.php'));
            }
        });
    }

    protected function protectTenantAssets(): void
    {
        TenantAssetsController::$tenancyMiddleware = [
            Middleware\InitializeTenancyByDomain::class,
            EnsureTenantIsActive::class,
        ];
    }

    protected function makeTenancyMiddlewareHighestPriority()
    {
        $tenancyMiddleware = [
            // Even higher priority than the initialization middleware
            Middleware\PreventAccessFromCentralDomains::class,

            Middleware\InitializeTenancyByDomain::class,
            Middleware\InitializeTenancyBySubdomain::class,
            Middleware\InitializeTenancyByDomainOrSubdomain::class,
            Middleware\InitializeTenancyByPath::class,
            Middleware\InitializeTenancyByRequestData::class,
        ];

        $kernel = $this->app[Kernel::class];

        foreach (array_reverse($tenancyMiddleware) as $middleware) {
            $kernel->prependToMiddlewarePriority($middleware);
        }

        $kernel->addToMiddlewarePriorityAfter(
            StartSession::class,
            Middleware\ScopeSessions::class,
        );

        $kernel->addToMiddlewarePriorityAfter(
            Middleware\ScopeSessions::class,
            EnsureTenantIsActive::class,
        );

        $kernel->addToMiddlewarePriorityAfter(
            EnsureTenantIsActive::class,
            UseWriterGuard::class,
        );
    }
}
