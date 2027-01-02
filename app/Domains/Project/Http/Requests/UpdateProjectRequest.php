<?php

namespace App\Domains\Project\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255', 'regex:#^[^\s~^:?*\[\\\\-][^\s~^:?*\[\\\\]*$#', 'not_regex:#\.\.|//|^/|/$#'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'branch.regex' => 'This is not a valid branch name.',
            'branch.not_regex' => 'This is not a valid branch name.',
        ];
    }
}
