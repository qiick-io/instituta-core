<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewBlockEnum;
use App\Services\GapReviewDecisionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ArrayType;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Validation\Rule;

/** Shared wire fields for one gap decision in either MCP preparation tool. */
final class GapReviewArgumentsService
{
    private const int MAX_REPLY_CITATIONS = 10;

    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'reason' => $schema->string()->enum(GapReviewDecisionService::ARCHIVE_REASONS)->description('Required to archive.'),
            'duplicate_of' => $schema->string()->format('uuid')->description('Original gap UUID, required for reason duplicate.'),
            'answer' => $schema->string()->max(GapReviewDecisionService::MAX_ANSWER_CHARACTERS)->description('Plain-text reply for the reporter, only for answer_only.'),
            'citations' => $schema->array()->items($schema->object([
                'item_id' => $schema->string()->format('uuid')->required(),
                'anchor' => $schema->string()->max(255)->required(),
                'section_hash' => $schema->string()->required(),
                'quote' => $schema->string()->max(300)->required(),
            ])->withoutAdditionalProperties())->min(1)->max(self::MAX_REPLY_CITATIONS)
                ->description('For answer_only. Pin exact sections the reporter can read. Required for a narrower reporter.'),
            'source_id' => $schema->string()->format('uuid')->description('The gap’s connected GitHub source, only for linked_pr.'),
            'pr_url' => $schema->string()->max(512)->description('The existing PR URL in that repository, only for linked_pr.'),
        ])->withoutAdditionalProperties();
    }

    public static function refusalsSchema(JsonSchema $schema): ArrayType
    {
        return $schema->array()->items($schema->object([
            'proposal_id' => $schema->string()->nullable()->required(),
            'gap_id' => $schema->string()->nullable()->required(),
            'reason' => $schema->string()->enum(array_values(array_unique([
                ...array_column(ReviewBlockEnum::cases(), 'value'),
                ...array_column(ContractErrorCodeEnum::cases(), 'value'),
            ])))->required(),
            'message' => $schema->string()->description('Why this gap was left out and how to correct it.'),
        ]));
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'gap_details' => ['sometimes', 'array:reason,duplicate_of,answer,source_id,pr_url,citations'],
            $prefix.'gap_details.reason' => ['sometimes', 'string', Rule::in(GapReviewDecisionService::ARCHIVE_REASONS)],
            $prefix.'gap_details.duplicate_of' => ['sometimes', 'string', 'uuid'],
            $prefix.'gap_details.answer' => ['sometimes', 'required', 'string', 'max:'.GapReviewDecisionService::MAX_ANSWER_CHARACTERS, 'regex:/\A(?:[^\p{C}\p{Zl}\p{Zp}]|\r?\n)+\z/u'],
            $prefix.'gap_details.citations' => ['sometimes', 'array', 'list', 'min:1', 'max:'.self::MAX_REPLY_CITATIONS],
            $prefix.'gap_details.citations.*' => ['required', 'array:item_id,anchor,section_hash,quote'],
            $prefix.'gap_details.citations.*.item_id' => ['required', 'uuid'],
            $prefix.'gap_details.citations.*.anchor' => ['required', 'string', 'max:255'],
            $prefix.'gap_details.citations.*.section_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            $prefix.'gap_details.citations.*.quote' => ['required', 'string', 'max:300'],
            $prefix.'gap_details.source_id' => ['sometimes', 'string', 'uuid'],
            $prefix.'gap_details.pr_url' => ['sometimes', 'string', 'max:512'],
        ];
    }
}
