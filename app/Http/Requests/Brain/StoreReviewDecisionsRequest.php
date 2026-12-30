<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Actions\PrepareReviewDecisionsAction;
use App\Brain\Enums\RoleEnum;
use App\Data\ReviewDecisionData;
use App\Enums\ReviewDecisionEnum;
use App\Services\GapReviewDecisionService;
use App\Services\SessionPerimeterService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** One decision for the proposals or gap reports a person selected in Review. */
final class StoreReviewDecisionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);

        return $this->user('web') !== null && app(InstitutaStepUpService::class)->allowsBrowserSession($this)
            && $perimeter !== null && ($this->isArchiving() ? $perimeter->role === RoleEnum::Owner : $perimeter->role !== RoleEnum::Guest);
    }

    public function isArchiving(): bool
    {
        return $this->input('decision') === ReviewDecisionEnum::Archive->value;
    }

    protected function prepareForValidation(): void
    {
        $gapIds = $this->input('gap_ids');
        if (is_array($gapIds) && count($gapIds) > PrepareReviewDecisionsAction::MAX_GAP_ENTRIES) {
            throw ValidationException::withMessages([
                'gap_ids' => __('Select at most :max gaps at once.', ['max' => PrepareReviewDecisionsAction::MAX_GAP_ENTRIES]),
            ]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in([ReviewDecisionEnum::Approve->value, ReviewDecisionEnum::Reject->value, ReviewDecisionEnum::Archive->value])],
            'proposal_ids' => [$this->isArchiving() ? 'prohibited' : 'required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_ENTRIES],
            'proposal_ids.*' => ['required', 'string', 'uuid', 'distinct:ignore_case'],
            'gap_ids' => [$this->isArchiving() ? 'required' : 'prohibited', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_GAP_ENTRIES],
            'gap_ids.*' => ['required', 'string', 'uuid', 'distinct:ignore_case'],
            'reason' => [$this->isArchiving() ? 'required' : 'prohibited', 'string', Rule::in(GapReviewDecisionService::BROWSER_ARCHIVE_REASONS)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['proposal_ids.max' => __('Select at most :max proposals at once.')];
    }

    /** @return non-empty-list<ReviewDecisionData> */
    public function decisions(): array
    {
        if ($this->isArchiving()) {
            /** @var non-empty-list<string> $gapIds Validated by rules(). */
            $gapIds = $this->validated('gap_ids');

            return array_map(fn (string $id): ReviewDecisionData => ReviewDecisionData::fromInput([
                'gap_id' => $id,
                'decision' => ReviewDecisionEnum::Archive->value,
                'gap_details' => ['reason' => $this->validated('reason')],
            ]), $gapIds);
        }

        /** @var non-empty-list<string> $proposalIds Validated by rules(). */
        $proposalIds = $this->validated('proposal_ids');

        return array_map(fn (string $id): ReviewDecisionData => ReviewDecisionData::fromInput(['proposal_id' => $id, 'decision' => $this->validated('decision')]), $proposalIds);
    }
}
