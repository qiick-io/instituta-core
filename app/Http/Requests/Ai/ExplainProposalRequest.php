<?php

declare(strict_types=1);

namespace App\Http\Requests\Ai;

/** A request to explain an open proposal with AI (#784). Same daily budget as the chat. */
class ExplainProposalRequest extends SendAiChatMessageRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }
}
