<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** Refuses a gap draft while giving the agent the scope and visibility to try next. */
final class GapDraftAudienceException extends ContractException
{
    /** @param array{scope_type: string, scope_id: string, visibility: string}|null $suggestedAudience */
    public function __construct(public readonly ?array $suggestedAudience)
    {
        parent::__construct(ContractErrorCodeEnum::InvalidChange, $suggestedAudience === null
            ? 'A cited item has a narrower audience than the draft. No common draft audience was found. Ask the owner how to proceed.'
            : 'A cited item has a narrower audience than the draft. Try a destination in the suggested scope and visibility, subject to its area and folder grants.');
    }
}
