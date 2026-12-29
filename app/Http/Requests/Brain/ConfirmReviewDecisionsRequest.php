<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Actions\PrepareReviewDecisionsAction;
use App\Data\LessonDecisionAnswerData;
use App\Models\ReviewDecisionSet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/** The entries a person left ticked. The decisions themselves come from the stored set, and the answers about lessons from the person. */
final class ConfirmReviewDecisionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $decisionSet = $this->route('decisionSet');
        abort_unless($decisionSet instanceof ReviewDecisionSet && $decisionSet->user_id === $this->user('web')?->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $entries = $this->input('entry_ids');
        if (is_array($entries) && count($entries) > PrepareReviewDecisionsAction::MAX_GAP_ENTRIES) {
            throw ValidationException::withMessages([
                'entry_ids' => __('validation.max.array', ['attribute' => 'entry_ids', 'max' => PrepareReviewDecisionsAction::MAX_GAP_ENTRIES]),
            ]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'entry_ids' => ['required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_GAP_ENTRIES],
            'entry_ids.*' => ['required', 'string', 'uuid', 'distinct:strict'],
            'lesson_answers' => ['sometimes', 'array', 'list', 'max:'.PrepareReviewDecisionsAction::MAX_ENTRIES],
            'lesson_answers.*' => ['required', 'array:entry_id,is_removing_check,note'],
            'lesson_answers.*.entry_id' => ['required', 'string', 'uuid', 'distinct:strict'],
            'lesson_answers.*.is_removing_check' => ['required', 'boolean'],
            'lesson_answers.*.note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, LessonDecisionAnswerData> By entry ID. */
    public function lessonAnswers(): array
    {
        $answers = [];
        foreach ($this->validated('lesson_answers', []) as $answer) {
            $answers[$answer['entry_id']] = new LessonDecisionAnswerData((bool) $answer['is_removing_check'], $answer['note'] ?? null);
        }

        return $answers;
    }
}
