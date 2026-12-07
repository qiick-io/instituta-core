<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\ValidatesGitCredentialFormTrait;
use App\Models\GitCredential;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Creates an organisation Git credential (#492).
 */
class StoreGitCredentialRequest extends FormRequest
{
    use ValidatesGitCredentialFormTrait;

    public function authorize(): bool
    {
        return ($this->user()?->can('create', GitCredential::class) ?? false)
            && $this->canPrepareSourceDraft();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->gitCredentialFormRules(requiresSecret: true);
    }
}
