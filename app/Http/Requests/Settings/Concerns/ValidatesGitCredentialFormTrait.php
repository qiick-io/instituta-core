<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings\Concerns;

use App\Enums\GitCredentialKindEnum;
use App\Models\Source;
use App\Services\GitAllowedHostService;
use App\Services\GitSourceSyncService;
use App\Services\SessionPerimeterService;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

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
            'source_remote_url' => ['bail', 'nullable', 'string', 'max:2048', $this->validateSourceRemote(...)],
        ];
    }

    /** A credential administrator can only start a repository draft in a scope they own. */
    protected function canPrepareSourceDraft(): bool
    {
        return $this->input('source_remote_url') === null
            || Gate::allows('create', [Source::class, app(SessionPerimeterService::class)->optionalPerimeter($this)]);
    }

    /** Apply the same remote checks as the connection probe before flashing a repository URL. */
    private function validateSourceRemote(string $attribute, string $value, Closure $fail): void
    {
        try {
            $remote = app(GitSourceSyncService::class)->validateRemote($value);
        } catch (InvalidArgumentException $exception) {
            $fail($exception->getMessage());

            return;
        }

        if ($remote['host'] !== $this->input('host')) {
            $fail(__('The repository host must match the credential host.'));
        }
    }
}
