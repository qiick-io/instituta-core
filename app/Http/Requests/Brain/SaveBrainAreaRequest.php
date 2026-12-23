<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Brain\Enums\ScopeTypeEnum;
use App\Models\BrainArea;
use App\Rules\StructureNameRule;
use App\Services\SessionPerimeterService;
use App\Services\SlugSuggestionService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the name of an area. A new area gets its key from the name, a rename names the existing key. */
final class SaveBrainAreaRequest extends FormRequest
{
    /**
     * The form names the organisation it was opened for, and the session must still have it selected. A person
     * with several organisations, or a tab left open after a switch, never writes to another one.
     */
    public function authorize(): bool
    {
        $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);

        return $perimeter?->scopeType === ScopeTypeEnum::Organisation && $perimeter->scopeId === $this->input('organisation_id')
            && $this->user()?->can('manage', [BrainArea::class, $perimeter->scopeId]) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:'.BrainArea::MAX_NAME_CHARACTERS, new StructureNameRule],
            'key' => $this->isMethod('POST')
                ? ['required', 'string', 'max:'.SlugSuggestionService::MAX_LENGTH, 'regex:'.SlugSuggestionService::PATTERN]
                : ['required', 'string', 'max:255'],
        ];
    }

    /** The organisation that authorize() matched with the session. */
    public function organisationId(): string
    {
        return $this->string('organisation_id')->toString();
    }

    protected function prepareForValidation(): void
    {
        if ($this->isMethod('POST')) {
            $this->merge(['key' => SlugSuggestionService::forName($this->string('name')->toString())]);
        }
    }
}
