<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalActionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\NativePublishingPolicyService;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Reuses live intake criteria for legacy rows while leaving the source drafts and receipts intact. */
final readonly class BackfillLessonCasesAction
{
    public const int MAX_BATCH = 1000;

    public function __construct(
        private AgentLessonDraftIntakeService $intake,
        private AgentLessonService $lessons,
        private AgentLessonCaseService $cases,
        private BrainRequestScopeService $scopes,
        private PerimeterScopeColumnsService $scopeColumns,
        private NativePublishingPolicyService $publishing,
        private BrainPerimeterActorResolverService $actors,
    ) {}

    /** @return array{after: string|null, merged: int} */
    public function execute(?string $after, int $batch): array
    {
        $rows = $this->drafts()->when($after !== null, static fn (Builder $query): Builder => $query->where('id', '>', $after))
            ->orderBy('id')->limit($batch + 1)->get(['id', 'organisation_id']);
        $page = $rows->take($batch);
        $merged = 0;
        foreach ($page as $row) {
            $merged += (int) DB::transaction(fn (): bool => $this->link($row), attempts: 3);
        }

        return ['after' => $rows->count() > $batch ? $page->last()?->id : null, 'merged' => $merged];
    }

    /** @return Builder<Proposal> */
    private function drafts(): Builder
    {
        return Proposal::query()->useWritePdo()->open()->reviewEntries()->where('action', ProposalActionEnum::Create)
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%')->whereNull('lesson_case_result');
    }

    private function link(Proposal $row): bool
    {
        if (Organisation::query()->lockForUpdate()->find($row->organisation_id) === null) {
            return false;
        }
        $alias = $this->drafts()->whereKey($row->id)->lockForUpdate()->first();
        if ($alias === null || $alias->product_id === null) {
            return false;
        }
        $source = Source::query()->useWritePdo()->where('provider', SourceProviderEnum::Native)->find($alias->source_id);
        $key = ApiKey::query()->useWritePdo()->find($alias->api_key_id);
        $draft = $this->lessons->forProposal($alias);
        if ($source === null || $key === null || $draft === null || $draft->content_signature === null
            || $draft->expires_at->isPast() || ! $this->lessons->isSafeForRecall($draft)) {
            return false;
        }
        try {
            $binding = $this->publishing->binding($key);
        } catch (ContractException) {
            return false;
        }

        // A console run has no API key on its request, so the perimeter checks act as the draft's key.
        return $this->actors->forConsoleCredential($key, fn (): bool => $this->linkAs($alias, $alias->product_id, $source, $key, $draft, $draft->content_signature), $binding);
    }

    private function linkAs(Proposal $alias, string $productId, Source $source, ApiKey $key, AgentLesson $draft, string $signature): bool
    {
        try {
            $perimeter = $this->scopeColumns->withinProduct($this->scopes->fromApiKey($key), $productId);
        } catch (InvalidArgumentException) {
            return false;
        }
        if ($perimeter === null || ! Proposal::query()->visibleIn($perimeter, [$alias->id])->exists()
            || ! $this->lessons->isReadable($perimeter, $draft) || ! $this->lessons->hasReadableEvidence($draft, $perimeter)) {
            return false;
        }
        $origin = DB::table('agent_lesson_occurrences')->where('lesson_id', $draft->id)->where('is_origin', true)->value('task_item_id');
        if (! is_string($origin)) {
            return false;
        }
        $canonical = $this->intake->candidate($perimeter, $source, $draft->product_id, $signature, [
            'activity_type' => $draft->activity_type, 'outcome_kind' => $draft->outcome_kind,
            'situation' => $draft->situation, 'what_happened' => $draft->what_happened, 'takeaway' => $draft->takeaway,
            'scope' => $draft->scope,
        ], $origin, before: $alias);

        if ($canonical === null || ! $this->copyCases($draft, $canonical->stable_key)) {
            return false;
        }
        Proposal::query()->where('canonical_proposal_id', $alias->id)->update(['canonical_proposal_id' => $canonical->id]);
        $alias->forceFill(['canonical_proposal_id' => $canonical->id])->save();

        return true;
    }

    /** Leave the alias open for individual review if all its cases cannot fit on the canonical draft. */
    private function copyCases(AgentLesson $draft, string $canonicalId): bool
    {
        $occurrences = DB::table('agent_lesson_occurrences');
        $existing = (clone $occurrences)->where('lesson_id', $canonicalId)->pluck('task_item_id');
        $new = (clone $occurrences)->where('lesson_id', $draft->id)->whereNotIn('task_item_id', $existing)->get();
        if ($existing->count() + $new->count() > AgentLessonDraftIntakeService::MAX_OCCURRENCES) {
            return false;
        }

        $operators = $this->cases->operators($draft->organisation_id)->mapWithKeys(fn (int $operator): array => [
            (string) $this->cases->operatorKey($draft->id, $operator) => $this->cases->operatorKey($canonicalId, $operator),
        ]);
        if ($new->isNotEmpty()) {
            $occurrences->insert($new->map(static fn (stdClass $row): array => [
                ...(array) $row,
                'lesson_id' => $canonicalId, 'is_origin' => false,
                'operator_key' => $operators->get((string) $row->operator_key),
                'evidence' => $row->evidence ?? ($row->is_origin && $draft->evidence !== null ? json_encode($draft->evidence, JSON_THROW_ON_ERROR) : null),
            ])->all());
        }

        return true;
    }
}
