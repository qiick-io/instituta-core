<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Foundation\Http\FormRequest;

/** Carries the requested recall state for the published lesson at the review URL. */
final class UpdateAgentLessonSuspensionRequest extends FormRequest
{
    public function authorize(InstitutaStepUpService $sessions): bool
    {
        return $sessions->allowsBrowserSession($this);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'is_suspended' => ['required', 'boolean'],
            'lesson_review_hash' => ['required_if:is_suspended,false,0', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'is_lesson_removing_check' => ['sometimes', 'required', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
