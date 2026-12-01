<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A person's display name: shared by self-service (settings) and admin rename. */
class RenameRequest extends FormRequest
{
    protected $errorBag = 'rename';

    public function authorize(): bool
    {
        return true;   // the routes' middleware (auth, 2fa, admin) and the controllers decide who may rename whom
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        // Control characters are rejected below, so only collapse when there are none (tabs/newlines must not become spaces).
        if (is_string($name) && ! preg_match('/[\p{Cc}\p{Cf}]/u', $name)) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $name))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Enter a name.',
            'name.max' => 'Keep the name to 60 characters or fewer.',
            'name.not_regex' => 'The name cannot contain control characters.',
        ];
    }
}
