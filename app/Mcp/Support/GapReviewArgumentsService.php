<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Services\GapReviewDecisionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Validation\Rule;

/** Shared wire fields for one gap decision in either MCP preparation tool. */
final class GapReviewArgumentsService
{
    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'reason' => $schema->string()->enum(GapReviewDecisionService::ARCHIVE_REASONS)->description('Required to archive.'),
            'duplicate_of' => $schema->string()->format('uuid')->description('Original gap UUID, required for reason duplicate.'),
            'answer' => $schema->string()->max(GapReviewDecisionService::MAX_ANSWER_CHARACTERS)->description('Plain-text reply for the reporter, only for answer_only.'),
            'source_id' => $schema->string()->format('uuid')->description('The gap’s connected GitHub source, only for linked_pr.'),
            'pr_url' => $schema->string()->max(512)->description('The existing PR URL in that repository, only for linked_pr.'),
        ])->withoutAdditionalProperties();
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'gap_details' => ['sometimes', 'array:reason,duplicate_of,answer,source_id,pr_url'],
            $prefix.'gap_details.reason' => ['sometimes', 'string', Rule::in(GapReviewDecisionService::ARCHIVE_REASONS)],
            $prefix.'gap_details.duplicate_of' => ['sometimes', 'string', 'uuid'],
            $prefix.'gap_details.answer' => ['sometimes', 'required', 'string', 'max:'.GapReviewDecisionService::MAX_ANSWER_CHARACTERS, 'regex:/\A(?:[^\p{C}\p{Zl}\p{Zp}]|\r?\n)+\z/u'],
            $prefix.'gap_details.source_id' => ['sometimes', 'string', 'uuid'],
            $prefix.'gap_details.pr_url' => ['sometimes', 'string', 'max:512'],
        ];
    }
}
