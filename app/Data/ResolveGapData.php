<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\GapTriageOutcomeEnum;

/** A validated gap result: one cited change for review, or one line on what is missing. */
final readonly class ResolveGapData
{
    /**
     * @param  non-empty-list<string>  $gapIds
     * @param  list<array{item_id: string, anchor: string, section_hash: string, quote: string}>  $citations
     */
    public function __construct(
        public array $gapIds,
        public GapTriageOutcomeEnum $outcome,
        #[\SensitiveParameter] public ?ProposeBrainChangeData $change,
        #[\SensitiveParameter] public array $citations,
        #[\SensitiveParameter] public ?string $missing,
        public ?string $couldAnswerPrincipalId,
        #[\SensitiveParameter] public ?string $couldAnswerRole,
    ) {}
}
