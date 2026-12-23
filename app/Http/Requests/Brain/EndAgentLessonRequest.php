<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Data\EndAgentLessonData;
use App\Enums\AgentLessonEndingEnum;
use App\Services\AgentLessonCaseService;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Carries what a reviewer decided about a published lesson: its ending, or a contradiction. */
final class EndAgentLessonRequest extends FormRequest
{
    public const string CONTRADICTION = 'contradicts_rule';

    public function authorize(InstitutaStepUpService $sessions): bool
    {
        return $sessions->allowsBrowserSession($this);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $promotion = 'required_if:decision,'.AgentLessonEndingEnum::PromotedToRule->value;

        return [
            'decision' => ['required', 'string', Rule::in([...array_column(AgentLessonEndingEnum::cases(), 'value'), self::CONTRADICTION])],
            'reference' => ['required_unless:decision,'.AgentLessonEndingEnum::FixedAtSource->value, 'nullable', 'string', 'max:1000'],
            'case_ids' => [$promotion, 'array', 'list', 'max:'.AgentLessonCaseService::MAX_OUTCOMES],
            'case_ids.*' => ['uuid', 'distinct:ignore_case'],
            'improvement_ref' => [$promotion, 'nullable', 'string', 'max:1000'],
            'is_verified' => [$promotion, 'accepted_if:decision,'.AgentLessonEndingEnum::PromotedToRule->value],
            'note' => ['required_if:decision,'.AgentLessonEndingEnum::FixedAtSource->value, 'nullable', 'string', 'max:2000'],
        ];
    }

    public function ending(): ?EndAgentLessonData
    {
        $ending = AgentLessonEndingEnum::tryFrom($this->string('decision')->toString());

        return $ending === null ? null : new EndAgentLessonData(
            $ending, $this->validated('reference'), array_values(array_map(strtolower(...), $this->validated('case_ids') ?? [])),
            $this->validated('improvement_ref'), $this->validated('note'),
        );
    }
}
