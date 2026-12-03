<?php

namespace App\Http\Requests\Writer;

use App\Models\Writer;
use App\Support\TenantHome;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $writer = $this->user('writer');

        return $writer instanceof Writer
            && TenantHome::fresh($writer)?->isTenantAdmin() === true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['brand_color', 'accent_color'] as $color) {
            if ($this->has($color)) {
                $normalized[$color] = strtolower(trim($this->string($color)->toString()));
            }
        }

        if ($this->has('app_name')) {
            $appName = trim($this->string('app_name')->toString());
            $normalized['app_name'] = $appName === '' ? null : $appName;
        }

        $this->merge($normalized);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'app_name' => ['nullable', 'string', 'max:255'],
            'brand_color' => ['required', 'regex:/^#[0-9a-f]{6}$/'],
            'accent_color' => ['required', 'regex:/^#[0-9a-f]{6}$/'],
            'logo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'app_name' => 'app name',
            'brand_color' => 'primary color',
            'accent_color' => 'accent color',
        ];
    }
}
