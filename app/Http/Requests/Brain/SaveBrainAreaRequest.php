<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Models\BrainArea;
use App\Models\User;
use App\Rules\StructureNameRule;
use App\Services\BrainClientsService;
use App\Services\SlugSuggestionService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the name of an area. A new area gets its key from the name, a rename names the existing key. */
final class SaveBrainAreaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', [BrainArea::class, $this->organisationId()]) === true;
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

    public function organisationId(): string
    {
        $user = $this->user();

        return ($user instanceof User ? app(BrainClientsService::class)->ownerOrganisationIdFor($user) : null) ?? '';
    }

    protected function prepareForValidation(): void
    {
        if ($this->isMethod('POST')) {
            $this->merge(['key' => SlugSuggestionService::forName($this->string('name')->toString())]);
        }
    }
}
