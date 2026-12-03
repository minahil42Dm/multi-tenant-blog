<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TenantStatus;
use App\Exceptions\TenantDeletionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DestroyTenantRequest;
use App\Http\Requests\StoreTenantRequest;
use App\Http\Requests\UpdateTenantRequest;
use App\Http\Requests\ValidateTenantStepRequest;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Tenant;
use App\Support\DomainName;
use App\Support\HomepageCache;
use App\Support\TenantBranding;
use App\Support\TenantId;
use App\Support\TenantLifecycle;
use App\Support\TenantOwner;
use App\Support\TenantWizardDraft;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TenantController extends Controller
{
    public const PER_PAGE = 10;

    public function dashboard(Request $request): Response
    {
        return Inertia::render('Admin/Dashboard', [
            'tenantCount' => Tenant::query()->count(),
            'roleLabel' => $request->user()->role?->label(),
        ]);
    }

    public function index(Request $request): Response
    {
        TenantWizardDraft::forget();

        $search = mb_substr(trim($request->string('search')->toString()), 0, 100);
        $status = TenantStatus::tryFrom($request->string('status')->toString());

        $paginator = Tenant::query()
            ->with('domains')
            ->when($search !== '', fn (Builder $query) => $this->applySearch($query, $search))
            ->when($status, fn (Builder $query) => $query->withStatus($status))
            ->latest()
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Tenants/Index', [
            'tenants' => collect($paginator->items())->map(fn (Tenant $tenant) => $this->summary($tenant))->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
                'links' => $paginator->linkCollection()->all(),
            ],
            'filters' => [
                'search' => $search,
                'status' => $status?->value ?? '',
            ],
            'statuses' => collect(TenantStatus::cases())
                ->map(fn (TenantStatus $case) => ['value' => $case->value, 'label' => $case->label()])
                ->all(),
            'totalTenants' => Tenant::query()->count(),
        ]);
    }

    public function show(Request $request, string $centralDomain, Tenant $tenant): Response
    {
        $tenant->load('domains');

        return Inertia::render('Admin/Tenants/Show', [
            'tenant' => $this->summary($tenant),
            'deleteConfirmation' => DestroyTenantRequest::confirmationValue($tenant),
            'ownerCredentials' => $this->ownerCredentials($request, $tenant),
        ]);
    }

    /**
     * What the first admin credentials card needs. Never includes the password itself;
     * that is only returned by TenantOwnerCredentialController::reveal().
     *
     * @return array{email: ?string, login_url: ?string, available: bool}|null
     */
    private function ownerCredentials(Request $request, Tenant $tenant): ?array
    {
        if (! $tenant->isActive()) {
            return null;
        }

        $credential = TenantOwner::credential($tenant);

        if ($credential === null) {
            return null;
        }

        try {
            $verified = TenantOwner::verify($tenant, $credential);
        } catch (Throwable $exception) {
            report($exception);
            $verified = ['email' => null, 'password' => null];
        }

        $domain = $tenant->primaryDomainName();
        $port = in_array($request->getPort(), [80, 443], true) ? '' : ':'.$request->getPort();

        return [
            'email' => $verified['email'],
            'login_url' => $domain !== null ? $request->getScheme().'://'.$domain.$port.'/login' : null,
            'available' => $verified['password'] !== null,
        ];
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Tenants/Create', [
            'platformDomain' => DomainName::platformDomain(),
            'dns' => DomainName::dnsTarget(),
            'tenantIdMaxLength' => TenantId::maxLength(),
            'reservedNames' => TenantId::reserved(),
            'brandingDefaults' => [
                'brand_color' => TenantBranding::DEFAULT_COLOR,
                'accent_color' => TenantBranding::DEFAULT_ACCENT_COLOR,
            ],
            'draft' => TenantWizardDraft::forPage(),
        ]);
    }

    public function validateStep(ValidateTenantStepRequest $request): RedirectResponse
    {
        TenantWizardDraft::remember($request->step(), $request->validated());

        return redirect()->route('admin.tenants.create');
    }

    public function store(StoreTenantRequest $request): RedirectResponse
    {
        try {
            $tenant = TenantLifecycle::provision(
                [
                    'id' => $request->validated('tenant_id'),
                    'name' => $request->validated('name'),
                    ...$request->branding(),
                ],
                $request->domains(),
                [
                    'name' => $request->validated('admin_name'),
                    'email' => $request->validated('admin_email'),
                ],
                $request->file('logo'),
                $request->user(),
            );
        } catch (Throwable $exception) {
            report($exception);

            $tenant = Tenant::query()->find($request->validated('tenant_id'));

            if ($tenant instanceof Tenant) {
                TenantWizardDraft::forget();

                return redirect()
                    ->route('admin.tenants.show', $tenant)
                    ->with('error', 'The tenant could not be provisioned. You can retry from this page.');
            }

            return back()->withErrors([
                'provisioning' => 'The tenant could not be provisioned. Nothing was created; please try again.',
            ]);
        }

        if ($tenant->isFailed()) {
            TenantWizardDraft::forget();

            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', 'The tenant could not be provisioned. You can retry from this page.');
        }

        if ($tenant->isActive()) {
            TenantWizardDraft::forget();

            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('success', 'Tenant created. '.$request->validated('admin_email').' can sign in at '.$request->primaryDomain().'/login with the generated password from the first admin credentials card.');
        }

        AuditLog::record('tenant.provisioning_requested', $request->user(), (string) $tenant->getTenantKey(), [
            'name' => $tenant->name,
            'domains' => $request->domains(),
            'primary_domain' => $request->primaryDomain(),
            'admin_email' => $request->validated('admin_email'),
        ]);

        TenantWizardDraft::forget();

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with('success', $tenant->name.' was submitted. Setup is running in the background.');
    }

    public function retryProvisioning(Request $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        if (! $tenant->isFailed()) {
            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', $tenant->name.' is not waiting to be retried.');
        }

        if (! $tenant->markProvisioning()) {
            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', 'A retry is already in progress for '.$tenant->name.'.');
        }

        TenantLifecycle::dispatchProvisioning($tenant, $request->user());
        AuditLog::record('tenant.provisioning_retried', $request->user(), (string) $tenant->getTenantKey());

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with('success', 'Provisioning started again. This page will update when it finishes.');
    }

    public function edit(string $centralDomain, Tenant $tenant): Response
    {
        $tenant->load('domains');

        return Inertia::render('Admin/Tenants/Edit', [
            'tenant' => $this->summary($tenant, withCounts: false),
        ]);
    }

    public function update(UpdateTenantRequest $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        $previous = $tenant->name;
        $tenant->name = $request->validated('name');
        $tenant->save();
        TenantBranding::forgetFor($tenant);

        AuditLog::record('tenant.updated', $request->user(), (string) $tenant->getTenantKey(), [
            'name' => $tenant->name,
            'previous_name' => $previous,
        ]);

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with('success', 'Tenant details saved.');
    }

    public function destroy(DestroyTenantRequest $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        if ($tenant->isProvisioning() || $tenant->isFailed()) {
            return $this->deleteIncomplete($request, $tenant);
        }

        if (! $tenant->isSuspended()) {
            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', 'Suspend '.$tenant->name.' before deleting it.');
        }

        $tenantId = (string) $tenant->getTenantKey();
        $name = $tenant->name;
        $domains = $tenant->domains()->pluck('domain')->all();

        try {
            TenantLifecycle::delete($tenant);
        } catch (TenantDeletionException $exception) {
            report($exception);

            AuditLog::record('tenant.delete_failed', $request->user(), $tenantId, [
                'name' => $name,
                'domains' => $domains,
                'database' => $exception->databaseName,
                'record_remains' => $exception->tenantRecordRemains,
            ]);

            if ($exception->tenantRecordRemains) {
                return redirect()
                    ->route('admin.tenants.show', $tenantId)
                    ->with('error', $name.' could not be deleted. Nothing was removed; please try again.');
            }

            return redirect()
                ->route('admin.tenants.index')
                ->with('error', $name.' was removed, but its database '.$exception->databaseName.' could not be dropped. It needs manual cleanup.');
        }

        AuditLog::record('tenant.deleted', $request->user(), $tenantId, [
            'name' => $name,
            'domains' => $domains,
        ]);

        return redirect()
            ->route('admin.tenants.index')
            ->with('success', $name.' and its database have been deleted.');
    }

    public function suspend(Request $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        if (! $tenant->suspend()) {
            return $this->redirectAfterStatusChange($request, $tenant)
                ->with('error', $tenant->name.' is already suspended.');
        }

        $this->forgetTenantCache($tenant);
        AuditLog::record('tenant.suspended', $request->user(), (string) $tenant->getTenantKey());

        return $this->redirectAfterStatusChange($request, $tenant)
            ->with('success', $tenant->name.' has been suspended.');
    }

    public function reactivate(Request $request, string $centralDomain, Tenant $tenant): RedirectResponse
    {
        if (! $tenant->reactivate()) {
            return $this->redirectAfterStatusChange($request, $tenant)
                ->with('error', $tenant->name.' is already active.');
        }

        $this->forgetTenantCache($tenant);
        AuditLog::record('tenant.reactivated', $request->user(), (string) $tenant->getTenantKey());

        return $this->redirectAfterStatusChange($request, $tenant)
            ->with('success', $tenant->name.' has been reactivated.');
    }

    /**
     * Tenant names live in the `data` JSON column, so the search compiles the JSON path
     * with the active grammar. `!` is the LIKE escape character on both MySQL and SQLite.
     *
     * @param  Builder<Tenant>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
        $name = $query->getQuery()->getGrammar()->wrap('data->name');

        $query->where(function (Builder $query) use ($pattern, $name): void {
            $query->whereRaw('lower('.$name.') like ? escape \'!\'', [$pattern])
                ->orWhereHas('domains', fn (Builder $domains) => $domains->whereRaw('lower(domain) like ? escape \'!\'', [$pattern]));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Tenant $tenant, bool $withCounts = true): array
    {
        $domains = $tenant->domains
            ->sortBy([['is_primary', 'desc'], ['domain', 'asc']])
            ->values();
        $branding = TenantBranding::settings($tenant);

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'domain' => $tenant->primaryDomainName(),
            'domains' => $domains->map(fn (Domain $domain) => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'is_primary' => (bool) $domain->is_primary,
            ])->all(),
            'is_suspended' => $tenant->isSuspended(),
            'is_active' => $tenant->isActive(),
            'is_provisioning' => $tenant->isProvisioning(),
            'is_failed' => $tenant->isFailed(),
            'status' => $tenant->status->value,
            'status_label' => $tenant->status->label(),
            'suspended_at' => $tenant->suspended_at?->toDayDateTimeString(),
            'provisioning_error' => $tenant->isFailed() ? $tenant->provisioning_error : null,
            'provisioning_failed_at' => $tenant->isFailed() ? $tenant->provisioning_failed_at?->toDayDateTimeString() : null,
            'created_at' => $tenant->created_at?->toDayDateTimeString(),
            ...($withCounts ? $this->counts($tenant) : []),
            'app_name' => $branding['app_name'],
            'brand_color' => $branding['brand_color'],
            'accent_color' => $branding['accent_color'],
            'logo_url' => TenantBranding::adminAssetUrl($tenant, 'logo'),
        ];
    }

    private function redirectAfterStatusChange(Request $request, Tenant $tenant): RedirectResponse
    {
        return $request->input('redirect_to') === 'show'
            ? redirect()->route('admin.tenants.show', $tenant)
            : redirect()->route('admin.tenants.index');
    }

    private function deleteIncomplete(Request $request, Tenant $tenant): RedirectResponse
    {
        $lock = Cache::lock('tenant-provisioning:'.$tenant->getTenantKey(), 10);

        if (! $lock->get()) {
            return redirect()
                ->route('admin.tenants.show', $tenant)
                ->with('error', $tenant->name.' is still being provisioned. Try deleting it again once that finishes.');
        }

        try {
            $tenant = $tenant->fresh() ?? $tenant;

            if ($tenant->isActive() || $tenant->isSuspended()) {
                return redirect()
                    ->route('admin.tenants.show', $tenant)
                    ->with('error', $tenant->name.' is no longer a failed provisioning and was not deleted.');
            }

            $tenantId = (string) $tenant->getTenantKey();
            $name = $tenant->name;
            $domains = $tenant->domains()->pluck('domain')->all();
            $ownsDatabase = (bool) $tenant->provisioning_owns_database;
            $databaseExisted = TenantId::databaseExists($tenantId);

            try {
                if ($ownsDatabase) {
                    TenantLifecycle::delete($tenant);
                } else {
                    TenantLifecycle::deleteWithoutDatabase($tenant);
                }
            } catch (TenantDeletionException $exception) {
                report($exception);

                return redirect()
                    ->route('admin.tenants.show', $tenantId)
                    ->with('error', $name.' could not be deleted. Nothing was removed; please try again.');
            }

            AuditLog::record('tenant.deleted', $request->user(), $tenantId, [
                'name' => $name,
                'domains' => $domains,
                'database_preserved' => ! $ownsDatabase && $databaseExisted,
            ]);

            $message = ! $ownsDatabase && $databaseExisted
                ? $name.' was removed. Its database already existed before provisioning, so it was left in place.'
                : $name.' and its unfinished setup have been deleted.';

            return redirect()->route('admin.tenants.index')->with('success', $message);
        } finally {
            $lock->release();
        }
    }

    private function forgetTenantCache(Tenant $tenant): void
    {
        try {
            $tenant->run(fn () => HomepageCache::forget());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return array{post_count: int, writer_count: int}
     */
    private function counts(Tenant $tenant): array
    {
        if ($tenant->isProvisioning() || $tenant->isFailed()) {
            return ['post_count' => 0, 'writer_count' => 0];
        }

        try {
            return $tenant->run(fn () => [
                'post_count' => (int) DB::table('posts')->count(),
                'writer_count' => (int) DB::table('users')->count(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return ['post_count' => 0, 'writer_count' => 0];
        }
    }
}
