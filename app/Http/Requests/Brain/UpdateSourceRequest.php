<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Enums\SourceProviderEnum;
use App\Http\Requests\Brain\Concerns\ValidatesSourceFormTrait;
use App\Models\Source;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * An owner edits a source from the Sources page (#201).
 */
class UpdateSourceRequest extends FormRequest
{
    use ValidatesSourceFormTrait;

    public function authorize(): bool
    {
        $source = $this->route('source');
        $user = $this->user();

        return $source instanceof Source && $user?->can('update', $source) === true
            && ($this->input('provider') !== SourceProviderEnum::Local->value || $user->can('registerLocal', Source::class));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->sourceFormRules();
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateGitCredentialAssignment($validator);
    }
}
