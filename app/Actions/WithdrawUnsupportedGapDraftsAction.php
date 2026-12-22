<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalStatusEnum;
use App\Models\EvidenceDependency;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\ProposalCitation;
use App\Services\ActivityEventLoggerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Withdraws waiting gap drafts that cite a removed item (#753): the reviewer could no longer check
 * them, and their text must not outlive an erased source. The gaps stay open for a new draft.
 */
final readonly class WithdrawUnsupportedGapDraftsAction
{
    public function __construct(private ActivityEventLoggerService $activity = new ActivityEventLoggerService) {}

    /**
     * Removals call this after their commit, so it takes its own locks in the global order: the
     * organisation, then its proposals. Until it runs, acceptance refuses such a draft.
     */
    public static function afterRemoval(): void
    {
        DB::afterCommit(static fn () => rescue(static fn () => app(self::class)->execute()));
    }

    public function execute(?string $organisationId = null): int
    {
        $withdrawn = 0;
        $organisations = $this->unsupported()->when($organisationId !== null, static fn (Builder $drafts) => $drafts->where('organisation_id', $organisationId))
            ->distinct()->orderBy('organisation_id')->pluck('organisation_id');

        foreach ($organisations as $id) {
            $withdrawn += DB::transaction(function () use ($id): int {
                if (Organisation::query()->lockForUpdate()->find($id) === null) {
                    return 0;
                }

                $drafts = $this->unsupported()->where('organisation_id', $id)->orderBy('id')->lockForUpdate()->get();
                foreach ($drafts as $draft) {
                    $draft->forceFill([
                        'status' => ProposalStatusEnum::Rejected,
                        'body' => null,
                        'replay_hash' => null,
                        'decision_note' => 'Withdrawn: a cited source was removed.',
                        'decided_at' => now(),
                    ])->save();
                    ProposalCitation::query()->where('proposal_id', $draft->id)->update(['quote' => null]);
                    $this->activity->log('brain', 'proposal.withdrawn', 'proposal.withdrawn', $draft, properties: [
                        'organisation_id' => $draft->organisation_id, 'proposal_id' => $draft->id, 'reason' => 'evidence_removed',
                    ]);
                }

                return $drafts->count();
            }, attempts: 3);
        }

        return $withdrawn;
    }

    /** @return Builder<Proposal> */
    private function unsupported(): Builder
    {
        return Proposal::query()->useWritePdo()->where('status', ProposalStatusEnum::Open)
            ->whereExists(EvidenceDependency::query()->selectRaw('1')->whereColumn('evidence_dependencies.proposal_id', 'proposals.id')->where('is_direct', true)
                ->whereNotExists(static fn (QueryBuilder $items): QueryBuilder => $items->selectRaw('1')->from('items')->whereColumn('items.id', 'evidence_dependencies.cited_item_id')));
    }
}
