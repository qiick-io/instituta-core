<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Services\GitAllowedHostService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates an ephemeral credential probe. The secret is never persisted from this request (#496).
 */
final class TestGitCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        $credential = $this->route('gitCredential');

        return $credential instanceof GitCredential
            ? ($this->user()?->can('update', $credential) ?? false)
            : ($this->user()?->can('create', GitCredential::class) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $hosts = app(GitAllowedHostService::class)->allowedHosts();
        $credential = $this->route('gitCredential');
        $hasSavedCredential = $credential instanceof GitCredential;
        $hostRules = ['bail', 'required', 'string', 'max:255', Rule::in($hosts)];

        // A stored secret may only be tested against the host it was saved for.
        if ($hasSavedCredential && $this->isNotFilled('secret')) {
            $hostRules[] = static function (string $attribute, mixed $value, Closure $fail) use ($credential): void {
                if ($value !== $credential->host) {
                    $fail('git-credentials.test.saved_host')->translate();
                }
            };
        }

        return [
            'host' => $hostRules,
            'kind' => ['required', Rule::enum(GitCredentialKindEnum::class)],
            'username' => ['nullable', 'required_if:kind,'.GitCredentialKindEnum::UsernameToken->value, 'string', 'max:255'],
            'secret' => [$hasSavedCredential ? 'nullable' : 'required', 'string', 'min:8', 'max:2048'],
            'remote_url' => ['bail', 'required', 'string', 'max:2048'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'remote_url.required' => __('git-credentials.test.url_required'),
            'secret.required' => __('git-credentials.test.secret_required'),
        ];
    }
}
