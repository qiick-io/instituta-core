<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Services\GitAllowedHostService;
use App\Services\ResolveGitAuthService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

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
        $storedCredential = $this->storedCredentialForProbe();
        $hostRules = ['bail', 'required', 'string', 'max:255', Rule::in($hosts)];

        // A stored secret may only be tested against the host it was saved for.
        if ($storedCredential !== null) {
            $hostRules[] = static function (string $attribute, mixed $value, Closure $fail) use ($storedCredential): void {
                if ($value !== $storedCredential->host) {
                    $fail('git-credentials.test.saved_host')->translate();
                }
            };
        }

        return [
            'host' => $hostRules,
            'kind' => ['required', Rule::enum(GitCredentialKindEnum::class)],
            'username' => ['nullable', 'required_if:kind,'.GitCredentialKindEnum::UsernameToken->value, 'string', 'max:255'],
            'secret' => [$storedCredential !== null ? 'nullable' : 'required', 'string', 'min:8', 'max:2048'],
            'remote_url' => ['bail', 'required', 'string', 'max:2048'],
        ];
    }

    /**
     * The saved authentication method and username belong to the stored secret.
     * A typed replacement still uses the authentication details in the draft.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $payload = parent::validationData();
        $storedCredential = $this->storedCredentialForProbe();

        if ($storedCredential !== null) {
            $payload['kind'] = $storedCredential->kind->value;
            try {
                $saved = app(ResolveGitAuthService::class)->fromCredential($storedCredential);
                $payload['username'] = $storedCredential->kind === GitCredentialKindEnum::UsernameToken ? $saved->username : null;
            } catch (\RuntimeException) {
                throw ValidationException::withMessages(['secret' => __('git-credentials.test.secret_required')]);
            }
        }

        return $payload;
    }

    /**
     * Reject an expired saved secret before the probe contacts the Git host.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->storedCredentialForProbe()?->isExpired()) {
                $validator->errors()->add('secret', __('git-credentials.test.saved_expired'));
            }
        }];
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

    private function storedCredentialForProbe(): ?GitCredential
    {
        $credential = $this->route('gitCredential');

        return $credential instanceof GitCredential && $this->isNotFilled('secret') ? $credential : null;
    }
}
