<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Writer\UpdateTenantSettingsRequest;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Impersonation;
use App\Support\TenantBranding;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class SettingsController extends Controller
{
    public function edit(): Response
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant, 403);

        $settings = TenantBranding::settings($tenant);

        return Inertia::render('Writer/Admin/Settings', [
            'settings' => [
                'app_name' => $settings['app_name'] ?? '',
                'brand_color' => $settings['brand_color'],
                'accent_color' => $settings['accent_color'],
                'logo_url' => TenantBranding::logoUrl($settings['logo']),
            ],
        ]);
    }

    public function update(UpdateTenantSettingsRequest $request): RedirectResponse
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant, 403);

        $previousLogo = $tenant->getAttribute('logo');
        $stored = null;

        if ($request->hasFile('logo')) {
            try {
                $stored = TenantBranding::storeAsset($request->file('logo'));
            } catch (Throwable $exception) {
                report($exception);

                return back()->withErrors(['logo' => 'The logo could not be uploaded. Nothing was changed.']);
            }
        }

        $attributes = [
            'app_name' => $request->validated('app_name'),
            'brand_color' => $request->validated('brand_color'),
            'accent_color' => $request->validated('accent_color'),
        ];

        if (is_string($stored)) {
            $attributes['logo'] = $stored;
        }

        try {
            $tenant->update($attributes);
        } catch (Throwable $exception) {
            report($exception);

            if (is_string($stored)) {
                TenantBranding::deleteAsset($tenant, $stored);
            }

            return back()->withErrors(['branding' => 'The settings could not be saved. Nothing was changed.']);
        }

        if (is_string($stored) && $previousLogo !== $stored) {
            TenantBranding::deleteAsset($tenant, is_string($previousLogo) ? $previousLogo : null);
        }

        TenantBranding::forget();

        $platform = Impersonation::details($request);
        $actor = $platform === null ? null : User::query()->find($platform['impersonator_id']);

        AuditLog::record('tenant.settings_updated', $actor, (string) $tenant->getTenantKey(), [
            'changed' => array_keys($attributes),
            'tenant_user_id' => $request->user('writer')?->getKey(),
        ]);

        return back()->with('success', 'Settings saved.');
    }
}
