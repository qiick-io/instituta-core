<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Enums\SourceProviderEnum;
use App\Http\Requests\Brain\Concerns\ValidatesSourceFormTrait;
use App\Models\Source;
use App\Services\SessionPerimeterService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A perimeter owner registers a source from the brain or the Repositories page.
 */
class StoreSourceRequest extends FormRequest
{
    use ValidatesSourceFormTrait;

    public function authorize(): bool
    {
        $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);

        return Gate::allows('create', [Source::class, $perimeter])
            && ($this->input('provider') !== SourceProviderEnum::Local->value || Gate::allows('registerLocal', Source::class));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->sourceFormRules(),
            'return_to' => ['nullable', Rule::in(['explorer', 'graph'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateGitCredentialAssignment($validator);
    }
}
