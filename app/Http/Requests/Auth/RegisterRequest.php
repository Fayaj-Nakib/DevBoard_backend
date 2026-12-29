<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            'terms' => ['accepted'],
            // Bot traps: a hidden field people never fill, and how long the form was open.
            'website' => ['nullable', 'max:0'],
            'form_elapsed_ms' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'terms.accepted' => 'Please accept the Terms of Service and Privacy Policy.',
            'website.max' => 'Registration failed. Please try again.',
        ];
    }
}
