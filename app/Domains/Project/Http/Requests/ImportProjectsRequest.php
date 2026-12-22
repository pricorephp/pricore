<?php

namespace App\Domains\Project\Http\Requests;

use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Rules\ValidRepositoryIdentifier;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportProjectsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Organization $organization */
        $organization = $this->route('organization');

        return [
            'provider' => ['required', 'string', Rule::enum(GitProvider::class)],
            'git_credential_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('user_git_credentials', 'uuid')
                    ->where('user_uuid', $this->user()?->uuid)
                    ->where('provider', (string) $this->input('provider')),
            ],
            'ssh_key_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('organization_ssh_keys', 'uuid')
                    ->where('organization_uuid', $organization->uuid),
            ],
            'repositories' => ['required', 'array', 'min:1', 'max:50'],
            'repositories.*.repo_identifier' => [
                'required',
                'string',
                'max:255',
                new ValidRepositoryIdentifier(GitProvider::tryFrom((string) $this->input('provider'))),
            ],
        ];
    }
}
