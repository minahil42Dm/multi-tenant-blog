<?php

namespace App\Http\Requests\Writer;

use App\Models\Writer;
use App\Support\TenantAbility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ProfileUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return TenantAbility::belongsToCurrentTenant($this->user('writer'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'current_password' => ['required_with:password', 'current_password:writer'],
        ];
    }

    public function writer(): Writer
    {
        $writer = $this->user('writer');

        abort_unless($writer instanceof Writer, 403);

        return $writer;
    }
}
