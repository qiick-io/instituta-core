<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Actions\PrepareReviewDecisionsAction;
use App\Brain\Enums\RoleEnum;
use App\Data\ReviewDecisionData;
use App\Enums\ReviewDecisionEnum;
use App\Services\SessionPerimeterService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One decision for the proposals a person selected in the list. */
final class StoreReviewDecisionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $perimeter = app(SessionPerimeterService::class)->optionalPerimeter($this);

        return $this->user('web') !== null && app(InstitutaStepUpService::class)->allowsBrowserSession($this)
            && $perimeter !== null && $perimeter->role !== RoleEnum::Guest;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in([ReviewDecisionEnum::Approve->value, ReviewDecisionEnum::Reject->value])],
            'proposal_ids' => ['required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_ENTRIES],
            'proposal_ids.*' => ['required', 'string', 'uuid', 'distinct:ignore_case'],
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
        /** @var non-empty-list<string> $proposalIds Validated by rules(). */
        $proposalIds = $this->validated('proposal_ids');

        return array_map(fn (string $id): ReviewDecisionData => ReviewDecisionData::fromInput(['proposal_id' => $id, 'decision' => $this->validated('decision')]), $proposalIds);
    }
}
