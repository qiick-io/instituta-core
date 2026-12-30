<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonService;
use Illuminate\Support\Facades\DB;

/** Removes lesson prose, citations and deliveries while retaining content-free history. */
final readonly class EraseAgentLessonsAction
{
    public function __construct(private AgentLessonCaseService $cases) {}

    /**
     * The caller holds the account erasure lock and transaction.
     *
     * @param  list<string>  $userIds
     * @param  list<string>  $reviewerPrincipalIds
     * @param  list<string>  $submitterPrincipalIds
     */
    public function execute(array $userIds, array $reviewerPrincipalIds, array $submitterPrincipalIds): int
    {
        $keys = ApiKey::query()->select('id')->whereIn('created_by', $userIds)->orWhereIn('owner_principal_id', $submitterPrincipalIds);
        $proposalIds = Proposal::query()->where('path', 'like', AgentLessonService::PATH_PREFIX.'%')
            ->whereHas('source', fn ($query) => $query->where('provider', SourceProviderEnum::Native))
            ->where(fn ($query) => $query->whereIn('proposed_by_principal_id', $submitterPrincipalIds)
                ->orWhereIn('decided_by_principal_id', $reviewerPrincipalIds)->orWhereIn('api_key_id', $keys))->pluck('id');
        $lessons = AgentLesson::query()->where(fn ($query) => $query
            ->whereIn('proposal_id', $proposalIds)->orWhereIn('approved_by_principal_id', $reviewerPrincipalIds));
        $proposalIds = $proposalIds->merge((clone $lessons)->pluck('proposal_id'))->unique();

        Proposal::query()->whereIn('id', $proposalIds)->whereNotNull('decision_note')->update(['decision_note' => null]);
        Proposal::query()->whereIn('id', $proposalIds)->where('status', ProposalStatusEnum::Open->value)
            ->update(['status' => ProposalStatusEnum::Rejected->value, 'body' => null]);

        DB::table('agent_lesson_submissions')->whereIn('proposal_id', $proposalIds)->orWhereIn('api_key_id', $keys)->delete();
        DB::table('agent_lesson_draft_buckets')->whereIn('api_key_id', $keys)->delete();

        foreach ($userIds as $userId) {
            $this->cases->forgetOperator((int) $userId);
        }
        // The ending stays without its author, or the closed lesson would return to recall.
        DB::table('agent_lesson_endings')->whereIn('ended_by_principal_id', $reviewerPrincipalIds)
            ->update(['ended_by_principal_id' => null, 'note' => null]);

        // Occurrence, outcome, ending and delivery rows reference the lesson with cascading deletes.
        return $lessons->delete();
    }
}
