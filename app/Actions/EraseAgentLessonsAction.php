<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Services\AgentLessonService;
use Illuminate\Support\Facades\DB;

/** Removes lesson prose, citations and deliveries while retaining content-free history. */
final class EraseAgentLessonsAction
{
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

        // Occurrence and delivery rows reference the lesson with cascading deletes.
        return $lessons->delete();
    }
}
