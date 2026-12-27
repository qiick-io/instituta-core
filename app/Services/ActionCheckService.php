<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonRecallData;
use App\Models\ApiKey;
use App\Models\VaultVersion;

/**
 * "Check before acting": the guidance that governs a described action, found with the retrieval of
 * instituta_context so both agree on which rules govern. It is advice. The server matches words and
 * never says that an action is allowed, so it has no such value. A weak match counts as none, and a
 * hidden document gives the same answer as a missing one.
 */
final readonly class ActionCheckService
{
    public const int MAX_DESCRIPTION_LENGTH = 1000;

    public const string OUTCOME_GUIDANCE_FOUND = 'guidance_found';

    public const string OUTCOME_NEEDS_PERSON = 'needs_person';

    public const array OUTCOMES = [self::OUTCOME_GUIDANCE_FOUND, self::OUTCOME_NEEDS_PERSON];

    public const string NEXT_STEP_GUIDANCE_FOUND = 'Read these rules and decisions before you act, because they matched by words and permit nothing, and if none of them covers this action, ask a person and report it with instituta_feedback.';

    public const string NEXT_STEP_NEEDS_PERSON = 'No readable rule or decision covers this action, so ask a person before you act and report it with instituta_feedback.';

    private const int DECISION_LIMIT = 3;

    public function __construct(private IndexedContractService $contract, private BrainResolvedService $resolved) {}

    /**
     * @param  string|null  $productId  A product the caller can see, already checked.
     * @return array<string, mixed>
     */
    public function check(
        PerimeterData $perimeter,
        ?ApiKey $apiKey,
        string $actionDescription,
        ?string $productId = null,
        ?VaultVersion $snapshot = null,
        ?string $activity = null,
        ?int $embeddingTimeoutSeconds = null,
    ): array {
        // Lessons need a credential to record their delivery. The web page checks without them.
        $lessonRecall = $apiKey === null ? null
            : new AgentLessonRecallData($activity, $actionDescription, $productId ?? $this->namedProductId($perimeter, $actionDescription));

        $pack = $this->contract->context(
            $perimeter,
            $apiKey,
            $actionDescription,
            $productId,
            budget: IndexedContractService::CONTEXT_DEFAULT_BUDGET,
            snapshot: $snapshot,
            embeddingTimeoutSeconds: $embeddingTimeoutSeconds,
            lessonRecall: $lessonRecall,
            isActionCheck: true,
        );

        $strictMatches = array_fill_keys($pack[IndexedContractService::ACTION_CHECK_MATCHES] ?? [], true);
        $decisions = [];
        foreach ($pack['sections'] as $section) {
            if ($section['authority'] === 'governing' && $section['type'] === 'decision' && isset($strictMatches[$section['item']])
                && count($decisions) < self::DECISION_LIMIT) {
                $decisions[] = [
                    'item' => $section['item'],
                    'title' => $section['title'],
                    'heading' => $section['heading'],
                    'citation' => $section['citation'],
                ];
            }
        }

        $isCovered = $pack['rules'] !== [] || $decisions !== [];

        return [
            'outcome' => $isCovered ? self::OUTCOME_GUIDANCE_FOUND : self::OUTCOME_NEEDS_PERSON,
            'rules' => $pack['rules'],
            'decisions' => $decisions,
            ...($lessonRecall === null ? [] : ['lessons' => $pack['lessons'] ?? []]),
            ...(isset($pack['lessons_reason']) ? ['lessons_reason' => $pack['lessons_reason']] : []),
            'next_step' => $isCovered ? self::NEXT_STEP_GUIDANCE_FOUND : self::NEXT_STEP_NEEDS_PERSON,
            'omitted_count' => $pack['omitted_count'],
            ...(isset($pack['snapshot']) ? ['snapshot' => $pack['snapshot']] : []),
            ...(isset($pack['session']) ? ['session' => $pack['session']] : []),
        ];
    }

    /** The product a broader credential means when the description names exactly one, as in context. */
    private function namedProductId(PerimeterData $perimeter, string $actionDescription): ?string
    {
        $named = $perimeter->scopeType === ScopeTypeEnum::Product ? null : $this->resolved->namedProducts($perimeter, $actionDescription);

        return $named?->count() === 1 ? $named->sole()->id : null;
    }
}
