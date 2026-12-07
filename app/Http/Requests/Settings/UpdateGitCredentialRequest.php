<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\ValidatesGitCredentialFormTrait;
use App\Models\GitCredential;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Updates an organisation Git credential. Secret is optional (replace only) (#492).
 */
class UpdateGitCredentialRequest extends FormRequest
{
    use ValidatesGitCredentialFormTrait;

    public function authorize(): bool
    {
        $credential = $this->route('gitCredential');

        return $credential instanceof GitCredential
            && ($this->user()?->can('update', $credential) ?? false)
            && $this->canPrepareSourceDraft();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->gitCredentialFormRules(requiresSecret: false);
    }
}
