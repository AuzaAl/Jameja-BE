<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class UnlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'password' => ['nullable', 'string', 'required_without:pin'],
            'pin' => ['nullable', 'string', 'regex:/^\d{4,8}$/', 'required_without:password'],
        ];
    }
}
