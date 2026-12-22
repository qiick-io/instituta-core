<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\RecordAgentLessonDeliveryAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Data\SearchQueryData;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Support\TokenEstimator;
use App\Data\AgentLessonRecallData;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Appends reviewed product lessons after the ordinary pack has consumed its budget. */
final readonly class AgentLessonRecallService
{
    private const int MAX_LESSONS = 2;

    private const int MAX_TOKENS = 300;

    private const int BUDGET_DIVISOR = 10;

    private const int MAX_CANDIDATES = 200;

    private const int MIN_MATCHED_TERMS = 2;

    private const int MAX_TRIGGER_TERMS = 24;

    private const float MIN_TRIGGER_COVERAGE = 0.34;

    public function __construct(
        private AgentLessonService $lessons,
        private BrainPerimeterQueryService $perimeters,
        private RecordAgentLessonDeliveryAction $deliveries,
    ) {}

    /**
     * The caller has validated the session, built the governing pack and opened a consistent read.
     *
     * @param  array<string, mixed>  $pack
     */
    public function append(array &$pack, PerimeterData $perimeter, ApiKey $key, AgentLessonRecallData $recall, VaultVersion $vault, ?string $area): void
    {
        $productId = $perimeter->scopeId;
        $organisationId = $key->organisation_id;
        $boundActivity = $key->metadata['lesson_activity_type'] ?? null;
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $perimeter->credentialId !== $key->id
            || $key->scope_type !== ScopeTypeEnum::Product || $key->scope_id !== $productId
            || $pack['product_id'] !== $productId || $organisationId === null || $vault->organisation_id !== $organisationId
            || ($boundActivity !== null && $recall->activity !== null && $boundActivity !== $recall->activity)
            || ! $this->lessons->isEnabled($organisationId, $productId, AgentLessonService::RECALL_ENABLED)) {
            return;
        }

        /** @var int $budget */
        $budget = $pack['budget'];
        /** @var int $tokensUsed */
        $tokensUsed = $pack['token_estimate'];
        /** @var string $task */
        $task = $pack['q'];
        /** @var string $session */
        $session = $pack['session'];
        /** @var list<array{token_estimate: int}> $sections */
        $sections = $pack['sections'];
        $remaining = min(
            self::MAX_TOKENS,
            intdiv($budget, self::BUDGET_DIVISOR),
            $budget - $tokensUsed,
            IndexedContractService::CONTEXT_RETRIEVAL_MAX_TOKENS - array_sum(array_column($sections, 'token_estimate')),
        );
        $terms = SearchQueryData::terms($recall->focus ?? $task);
        if ($remaining <= 0 || count($terms) < self::MIN_MATCHED_TERMS) {
            return;
        }

        $candidates = $this->candidates($organisationId, $productId, $boundActivity ?? $recall->activity, $vault, $session);
        $itemIds = [];
        foreach ($candidates as $candidate) {
            if ($candidate->item_id !== null) {
                $itemIds[] = $candidate->item_id;
            }
        }
        if ($itemIds === []) {
            return;
        }

        $items = $this->perimeters->restrict(Item::query(), $perimeter, shouldUseRecordLookup: true, recordIds: $itemIds)
            ->whereIn('id', $itemIds)->where('organisation_id', $organisationId)->where('product_id', $productId)
            ->where('status', ItemStatusEnum::Active->value)->where('trust_level', TrustLevelEnum::Untrusted->value)
            ->when($area !== null, fn ($query) => $query->where('area', $area))
            ->get()->keyBy('id');

        $ranked = [];
        foreach ($candidates as $lesson) {
            $item = $items->get($lesson->item_id);
            if ($item === null || $item->source_id !== $lesson->source_id || $item->stable_key !== $lesson->id
                || $lesson->getAttribute('reviewed_key') !== $lesson->id
                || $item->path !== AgentLessonService::path($lesson->id)
                || (int) $item->getRawOriginal('revision_generation') !== (int) $lesson->getAttribute('reviewed_generation')) {
                continue;
            }

            $trigger = array_slice(SearchQueryData::terms($lesson->situation), 0, self::MAX_TRIGGER_TERMS);
            $matches = count(array_intersect($trigger, $terms));
            if ($matches >= self::MIN_MATCHED_TERMS && $matches >= count($trigger) * self::MIN_TRIGGER_COVERAGE) {
                $ranked[] = ['lesson' => $lesson, 'item' => $item, 'score' => $matches];
            }
        }
        usort($ranked, static fn (array $left, array $right): int => ($right['score'] <=> $left['score']) ?: strcmp($left['lesson']->id, $right['lesson']->id));

        /** @var list<array{statement: string}> $rules */
        $rules = $pack['rules'];
        $statements = array_column($rules, 'statement');
        $delivered = [];
        $submitters = [];
        $issuers = [];
        foreach ($ranked as ['lesson' => $lesson, 'item' => $item]) {
            $submitter = $lesson->getAttribute('submitter');
            $issuer = $lesson->getAttribute('issuer');
            if (($submitter !== null && isset($submitters[$submitter])) || ($issuer !== null && isset($issuers[$issuer]))
                || $this->isCoveredByRule($lesson->takeaway, $statements) || ! $this->lessons->isSafeForRecall($lesson)) {
                continue;
            }

            $evidence = [
                'lesson_id' => $lesson->id,
                'activity_type' => $lesson->activity_type,
                'outcome_kind' => $lesson->outcome_kind,
                'markdown' => '> '.$lesson->takeaway,
                'trust' => TrustLevelEnum::Untrusted->value,
                'authority' => 'evidence',
                'citation' => [
                    'path' => $item->path,
                    'section' => AgentLessonService::ANCHOR,
                    'revision_id' => $lesson->native_revision_id,
                ],
            ];
            $estimate = TokenEstimator::forText(json_encode(
                [...$evidence, 'token_estimate' => self::MAX_TOKENS],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
            if ($estimate > $remaining || ! $this->deliveries->execute($lesson, $session)) {
                continue;
            }

            $delivered[] = [...$evidence, 'token_estimate' => $estimate];
            $remaining -= $estimate;
            $tokensUsed += $estimate;
            if ($submitter !== null) {
                $submitters[$submitter] = true;
            }
            if ($issuer !== null) {
                $issuers[$issuer] = true;
            }
            if (count($delivered) === self::MAX_LESSONS) {
                break;
            }
        }

        if ($delivered !== []) {
            $pack['token_estimate'] = $tokensUsed;
            $pack['lessons'] = $delivered;
        }
    }

    /** @return Collection<int, AgentLesson> */
    private function candidates(string $organisationId, string $productId, ?string $activity, VaultVersion $vault, string $session): Collection
    {
        // shortcut: bound the pilot scan to 200 scoped rows. Index reviewed triggers before expanding the pilot.
        return AgentLesson::query()->useWritePdo()
            ->join('proposals', 'proposals.id', '=', 'agent_lessons.proposal_id')
            ->leftJoin('api_keys', 'api_keys.id', '=', 'proposals.api_key_id')
            ->join('sources', 'sources.id', '=', 'agent_lessons.source_id')
            ->join('item_revisions', 'item_revisions.id', '=', 'agent_lessons.native_revision_id')
            ->where('agent_lessons.organisation_id', $organisationId)->where('agent_lessons.product_id', $productId)
            ->where('sources.organisation_id', $organisationId)->where('sources.product_id', $productId)
            ->where('sources.scope_type', ScopeTypeEnum::Product->value)->where('sources.provider', SourceProviderEnum::Native->value)
            ->whereNull('sources.scope_rewrite_id')
            ->where('proposals.organisation_id', $organisationId)->where('proposals.product_id', $productId)
            ->whereColumn('proposals.source_id', 'agent_lessons.source_id')
            ->where('proposals.status', ProposalStatusEnum::Accepted->value)
            ->where('proposals.materialisation_status', ProposalMaterialisationStatusEnum::Applied->value)
            ->where('proposals.publication_method', 'reviewed')
            ->whereColumn('proposals.item_revision_id', 'agent_lessons.native_revision_id')
            ->whereColumn('item_revisions.item_id', 'agent_lessons.item_id')
            ->whereColumn('item_revisions.source_id', 'agent_lessons.source_id')
            ->where('item_revisions.organisation_id', $organisationId)->where('item_revisions.product_id', $productId)
            ->where('item_revisions.binding_generation', 0)->whereNull('item_revisions.withdrawn_at')
            ->whereIn('item_revisions.id', DB::table('vault_version_items')->where('vault_version_id', $vault->id)->select('item_revision_id'))
            ->whereNotIn('agent_lessons.id', DB::table('agent_lesson_deliveries')->where('agent_session_id', $session)->select('lesson_id'))
            ->whereNull('agent_lessons.suspended_at')->where('agent_lessons.expires_at', '>', now('UTC'))
            ->when($activity !== null, fn ($query) => $query->where('agent_lessons.activity_type', $activity))
            ->orderBy('agent_lessons.id')->limit(self::MAX_CANDIDATES)
            ->get(['agent_lessons.*', 'item_revisions.revision_generation as reviewed_generation', 'proposals.stable_key as reviewed_key',
                'proposals.proposed_by_principal_id as submitter', 'api_keys.created_by as issuer']);
    }

    /**
     * Suppress verbatim guidance already delivered from an authoritative rule.
     *
     * @param  list<string>  $statements
     */
    private function isCoveredByRule(string $takeaway, array $statements): bool
    {
        foreach ($statements as $statement) {
            if (mb_stripos($statement, $takeaway) !== false) {
                return true;
            }
        }

        return false;
    }
}
