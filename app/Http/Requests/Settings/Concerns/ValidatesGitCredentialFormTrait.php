<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings\Concerns;

use App\Enums\GitCredentialKindEnum;
use App\Services\GitAllowedHostService;
use Illuminate\Validation\Rule;

/**
 * Shared create/update rules for organisation Git credentials (#492).
 */
trait ValidatesGitCredentialFormTrait
{
    /**
     * @return array<string, mixed>
     */
    protected function gitCredentialFormRules(bool $requiresSecret): array
    {
        $hosts = app(GitAllowedHostService::class)->allowedHosts();

        return [
            'name' => ['required', 'string', 'max:255'],
            'host' => ['required', 'string', 'max:255', Rule::in($hosts)],
            'kind' => ['required', Rule::enum(GitCredentialKindEnum::class)],
            'username' => ['nullable', 'required_if:kind,'.GitCredentialKindEnum::UsernameToken->value, 'string', 'max:255'],
            'secret' => [$requiresSecret ? 'required' : 'nullable', 'string', 'min:8', 'max:2048'],
            'expires_at' => ['required', 'date_format:Y-m-d', 'after:today'],
        ];
    }
}
