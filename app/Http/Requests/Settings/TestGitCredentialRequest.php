<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\GitCredentialKindEnum;
use App\Enums\PermissionEnum;
use App\Models\GitCredential;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\GitAllowedHostService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates an ephemeral credential probe. The secret is never persisted from this request (#496).
 */
final class TestGitCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        return app(EffectivePermissionResolverService::class)
            ->hasPermission($user, PermissionEnum::CanManageGitCredentials->value)
            && $user->can('create', GitCredential::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $hosts = app(GitAllowedHostService::class)->allowedHosts();

        return [
            'host' => ['required', 'string', 'max:255', Rule::in($hosts)],
            'kind' => ['required', Rule::enum(GitCredentialKindEnum::class)],
            'username' => ['nullable', 'required_if:kind,'.GitCredentialKindEnum::UsernameToken->value, 'string', 'max:255'],
            'secret' => ['required', 'string', 'min:8', 'max:2048'],
            'remote_url' => ['required', 'string', 'max:2048'],
        ];
    }
}
