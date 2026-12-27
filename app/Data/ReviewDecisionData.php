<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ReviewDecisionEnum;

/** One validated choice for a decision set: exactly one of the IDs is set. */
final readonly class ReviewDecisionData
{
    public function __construct(
        public ?string $proposalId,
        public ?string $gapId,
        public ReviewDecisionEnum $decision,
        #[\SensitiveParameter] public ?string $note,
        public bool $isMarkedRemovingCheck = false,
        public ?string $reviewVersion = null,
    ) {}

    /** @param array{proposal_id?: string|null, gap_id?: string|null, decision: string, note?: string|null, removes_check?: bool|null, review_version?: string|null} $input */
    public static function fromInput(#[\SensitiveParameter] array $input): self
    {
        $identifier = static fn (?string $id): ?string => $id === null ? null : strtolower($id);

        return new self($identifier($input['proposal_id'] ?? null), $identifier($input['gap_id'] ?? null), ReviewDecisionEnum::from($input['decision']), $input['note'] ?? null, $input['removes_check'] ?? false, $input['review_version'] ?? null);
    }
}
