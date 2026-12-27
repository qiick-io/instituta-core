<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonData;
use App\Data\AgentLessonSignalData;
use App\Data\IdempotencyKeyData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Admits lesson drafts, from a signal or without one. Every method runs under the
 * organisation lock of the submission, so counts and duplicates hold under concurrent calls.
 */
final readonly class AgentLessonDraftIntakeService
{
    public const int MAX_OCCURRENCES = 100;

    private const string WIDER_LIMIT_REACHED = 'No more lesson drafts can be opened with this connection for now.';

    public function __construct(private AgentLessonService $lessons, private NativePublishingPolicyService $publishing, private AgentLessonCaseService $cases) {}

    public function assertEnabled(Source $source, AgentLessonData $lesson, AgentLessonSignalData $signal): void
    {
        if (! $this->lessons->isEnabled($source->organisation_id, $lesson->productId, $signal->signal->settingKey())) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Lesson drafts from this signal are off for the product. A product owner can turn the event on in Settings → Agent lessons. Skip the lesson. Send it without signal and occurrence_ref only if the person asks for it. The draft limits apply either way.');
        }
    }

    /**
     * The task record the caller cites, resolved like any other read of theirs. Its item ID is the
     * identity every worker shares, whichever reference each one sent. Only a caller that proposes a
     * lesson is told about saving a missing record.
     */
    public function taskItemId(PerimeterData $perimeter, string $reference, bool $isProposing = false): string
    {
        $task = app(ItemReferenceService::class)->named($perimeter, $reference)->first();
        if ($task === null || AgentLessonService::isReservedPath($task->path)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'occurrence_ref is not a task record in your perimeter. Send the item ID, URI, stable key or path of an Instituta record you can read. A pull request, ticket or CI link is not one.'
                .($isProposing ? rtrim(' '.app(AgentLessonTaskRecordService::class)->help($perimeter)) : ''));
        }

        return $task->id;
    }

    /**
     * Merge only byte-for-byte screened text. The normalized signature only finds candidates.
     * Each case keeps its own pins, which have already passed the caller's live evidence checks.
     */
    public function countDuplicate(PerimeterData $perimeter, ApiKey $key, Source $source, AgentLessonData $lesson, string $taskItemId, AgentLessonSignalData $signal, ?IdempotencyKeyData $binding): ?Proposal
    {
        $proposal = $this->candidate($perimeter, $source, $lesson->productId, self::contentSignature($lesson), $lesson->fields(), $taskItemId);
        if ($proposal === null) {
            return null;
        }

        $this->publishing->author($this->asSubmittedBy($proposal, $perimeter, $key), $source, null, $key);
        if (app(AgentLessonEvidenceService::class)->readable($lesson->evidence, $source->organisation_id, $perimeter) === null) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'A pinned record is missing, outdated or not readable with this connection. '.AgentLessonData::EVIDENCE_HELP);
        }
        $result = $this->recordOccurrence($proposal->stable_key, $taskItemId, $key, $signal, $lesson->evidence);
        if ($binding !== null) {
            DB::table('agent_lesson_submissions')->insert([
                'proposal_id' => $proposal->id, 'api_key_id' => $key->id, 'created_at' => now('UTC'),
                'idempotency_key' => $binding->key, 'idempotency_fingerprint' => $binding->fingerprint,
                'case_result' => $result,
            ]);
        }

        return $proposal->forceFill(['lesson_case_result' => $result]);
    }

    /**
     * @param  array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}}  $fields
     */
    public function candidate(PerimeterData $perimeter, Source $source, string $productId, string $signature, array $fields, string $taskItemId, ?Proposal $before = null): ?Proposal
    {
        $matches = AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $productId)->where('source_id', $source->id)
            ->where('content_signature', $signature)->where('expires_at', '>', now('UTC'))->whereNull('item_id')->get()
            ->filter(static fn (AgentLesson $draft): bool => $draft->activity_type === $fields['activity_type']
                && $draft->outcome_kind === $fields['outcome_kind'] && $draft->situation === $fields['situation']
                && $draft->what_happened === $fields['what_happened'] && $draft->takeaway === $fields['takeaway']
                && $draft->scope === $fields['scope']);
        if ($matches->isEmpty()) {
            return null;
        }

        $matches = $this->lessons->readable($perimeter, $matches);
        $evidence = $this->lessons->readableEvidence($perimeter, $matches);
        $origins = DB::table('agent_lesson_occurrences')->useWritePdo()
            ->whereIn('lesson_id', $matches->pluck('id'))->where('is_origin', true)->pluck('task_item_id', 'lesson_id')->all();
        $tasks = Item::query()->withinPerimeter($perimeter)->whereIn('items.id', array_unique([$taskItemId, ...array_values($origins)]))->get()->keyBy('id');
        $incoming = $tasks->get($taskItemId);
        $matches = $matches->filter(fn (AgentLesson $draft): bool => isset($evidence[$draft->id])
            && $this->hasEquivalentAudience($tasks->get($origins[$draft->id] ?? ''), $incoming));
        if ($matches->isEmpty()) {
            return null;
        }

        $proposals = Proposal::query()->useWritePdo()->visibleIn($perimeter, array_values($matches->pluck('proposal_id')->all()))
            ->where('status', ProposalStatusEnum::Open)->reviewEntries()->where('action', ProposalActionEnum::Create);
        if ($before !== null) {
            $proposals->where(static fn (Builder $older): Builder => $older
                ->where('created_at', '<', $before->created_at)->orWhere(static fn (Builder $sameTime): Builder => $sameTime
                ->where('created_at', $before->created_at)->where('id', '<', $before->id)));
        }

        return $proposals->orderBy('created_at')->orderBy('id')->first();
    }

    /** Origin access is never widened. Case evidence keeps its own access checks during review. */
    private function hasEquivalentAudience(?Item $first, ?Item $second): bool
    {
        if ($first === null || $second === null || $first->personal_data_consent_id !== null || $second->personal_data_consent_id !== null
            || $first->organisation_id !== $second->organisation_id || $first->source_id !== $second->source_id
            || $first->company_id !== $second->company_id || $first->product_id !== $second->product_id
            || $first->area !== $second->area || $first->visibility !== $second->visibility) {
            return false;
        }
        $firstPath = PerimeterData::normalisePath($first->path);
        $secondPath = PerimeterData::normalisePath($second->path);
        if ($firstPath === $secondPath) {
            return true;
        }
        if (dirname($firstPath) !== dirname($secondPath)) {
            return false;
        }

        // Folder grants cover both siblings. An exact record prefix can distinguish them.
        $constraints = DB::table('resource_grants')->useWritePdo()->where('organisation_id', $first->organisation_id)
            ->where('resource_type', BrainResourceRegistryService::RESOURCE)->whereNull('revoked_at')
            ->whereIn('scope_public_id', array_filter([$first->organisation_id, $first->company_id, $first->product_id]))
            ->pluck('constraints');
        foreach ($constraints as $stored) {
            $constraint = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);
            $branches = $constraint['access.any-of'] ?? [$constraint];
            $prefixes = array_column(array_column($branches, BrainResourceRegistryService::PATH_PREFIXES), 'value');
            if (in_array($firstPath, $prefixes, true) !== in_array($secondPath, $prefixes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The draft a retry key was counted on, carrying this caller and the fingerprint of that report.
     * It is never saved.
     */
    public function boundDuplicate(PerimeterData $perimeter, ApiKey $key, IdempotencyKeyData $binding): ?Proposal
    {
        $submission = DB::table('agent_lesson_submissions')->useWritePdo()
            ->where('api_key_id', $key->id)->where('idempotency_key', $binding->key)->first();
        if ($submission === null) {
            return null;
        }

        $proposal = Proposal::query()->useWritePdo()->visibleIn($perimeter, [(string) $submission->proposal_id])->first()
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');

        return $this->asSubmittedBy($proposal, $perimeter, $key)
            ->forceFill([
                'id' => $proposal->id, 'idempotency_fingerprint' => $submission->idempotency_fingerprint,
                'lesson_case_result' => $submission->case_result,
            ]);
    }

    /** Resolve retained submission IDs through live, scope-checked canonical proposals. */
    public function canonical(PerimeterData $perimeter, Proposal $proposal): Proposal
    {
        $id = $proposal->canonical_proposal_id ?? $proposal->id;

        return Proposal::query()->useWritePdo()->visibleIn($perimeter, [$id])->whereNull('canonical_proposal_id')->first()
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');
    }

    private function asSubmittedBy(Proposal $proposal, PerimeterData $perimeter, ApiKey $key): Proposal
    {
        return $proposal->replicate()->forceFill(['proposed_by_principal_id' => $perimeter->principalId, 'api_key_id' => $key->id]);
    }

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $evidence */
    public function recordDraft(string $proposalId, string $lessonId, string $taskItemId, ApiKey $key, AgentLessonSignalData $signal, array $evidence): void
    {
        DB::table('agent_lesson_submissions')->insert(['proposal_id' => $proposalId, 'created_at' => now('UTC')]);
        $this->recordOccurrence($lessonId, $taskItemId, $key, $signal, $evidence, isOrigin: true);
    }

    /** @param list<array{item_id: string, revision_id: string, anchor?: string}> $evidence */
    private function recordOccurrence(string $lessonId, string $taskItemId, ApiKey $key, AgentLessonSignalData $signal, array $evidence, bool $isOrigin = false): string
    {
        $occurrences = DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId);
        if ((clone $occurrences)->where('task_item_id', $taskItemId)->exists()) {
            return 'already_recorded';
        }
        if ($occurrences->count() >= self::MAX_OCCURRENCES) {
            return 'at_capacity';
        }

        $occurrences->insert([
            'lesson_id' => $lessonId, 'task_item_id' => $taskItemId, 'is_origin' => $isOrigin,
            'operator_key' => $this->cases->operatorKey($lessonId, $key->created_by),
            'recorded_on' => now('UTC')->toDateString(),
            'counted_on' => $isOrigin ? null : $this->cases->countedOn($lessonId, $signal->session),
            'agent_session_id' => $signal->session, 'signal' => $signal->signal->value,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
        ]);

        return 'added';
    }

    /** Bound what agents can put in front of a reviewer. The signal is the caller's own label, so it does not matter here. */
    public function assertCapacity(PerimeterData $perimeter, ApiKey $key, Source $source): void
    {
        $problem = $this->capacityProblem($perimeter->principalId, $key, $source->organisation_id, (string) $source->product_id);
        if ($problem !== null) {
            throw new ContractException(ContractErrorCodeEnum::QuotaExceeded, $problem.' Continue the task and leave the lesson for a later one.');
        }
    }

    /** Which limit for lesson drafts is reached in this product, or null. */
    public function capacityProblem(string $principalId, ApiKey $key, string $organisationId, string $productId, ?int $dailyLimit = null): ?string
    {
        return $this->capacity($principalId, $key, $organisationId, $productId, $dailyLimit)['problem'];
    }

    /**
     * Read enforcement and remaining capacity together so guidance agrees with submission.
     *
     * @return array{problem: string|null, drafts_remaining: int, open_draft_count: int}
     */
    public function capacity(string $principalId, ApiKey $key, string $organisationId, string $productId, ?int $dailyLimit = null): array
    {
        $since = now('UTC')->subDay();
        // The proposal stays after a rejection deletes the lesson, so rejected drafts count too.
        $drafts = Proposal::query()->useWritePdo()->where('organisation_id', $organisationId)->where('action', ProposalActionEnum::Create)
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%')
            ->whereIn('source_id', Source::query()->select('id')->where('organisation_id', $organisationId)->where('provider', SourceProviderEnum::Native));
        $today = (clone $drafts)->where('created_at', '>', $since);
        // Every credential has its own day in a product. All credentials of one issuer share the rest, so more keys do not fill the queue.
        $byIssuer = static fn (Builder $entries): Builder => $entries
            ->where(static fn (Builder $query): Builder => $query->where('proposed_by_principal_id', $principalId)
                ->when($key->created_by !== null, static fn (Builder $query): Builder => $query->orWhereIn('api_key_id', ApiKey::query()->where('created_by', $key->created_by)->select('id'))));

        $daily = $dailyLimit ?? $this->lessons->dailyDraftLimit($organisationId, $productId);
        [$perPerson, $perOrganisation, $openLimit] = app(AgentLessonSettingsService::class)->sharedDraftLimits($organisationId);

        // A key for one product or client must not learn how active the rest of the organisation is.
        $isOrganisationKey = $key->scope_type === ScopeTypeEnum::Organisation;
        $describe = static fn (string $limit): string => $isOrganisationKey ? $limit : self::WIDER_LIMIT_REACHED;

        // One statement, because the first context answer of every task asks for all four. A missing row must fail, not count as zero.
        $counts = DB::query()->useWritePdo()
            ->selectSub((clone $today)->where('product_id', $productId)->where('api_key_id', $key->id)->selectRaw('count(*)'), 'by_connection')
            ->selectSub($byIssuer($drafts->where('product_id', $productId)->where('status', ProposalStatusEnum::Open))->selectRaw('count(*)'), 'open_by_issuer')
            ->selectSub($byIssuer(clone $today)->selectRaw('count(*)'), 'by_issuer')
            ->selectSub($today->selectRaw('count(*)'), 'by_organisation')
            ->sole();

        $problem = match (true) {
            (int) $counts->by_connection >= $daily => 'This connection reached its limit of '.$daily.' lesson drafts in 24 hours for this product.',
            (int) $counts->open_by_issuer >= $openLimit => 'The limit of '.$openLimit.' open lesson drafts for this product is reached. A person has to review some first.',
            (int) $counts->by_issuer >= $perPerson => $describe('The person who created this connection reached their share of '.$perPerson.' lesson drafts in 24 hours, across all their connections and products.'),
            (int) $counts->by_organisation >= $perOrganisation => $describe('The organisation reached its limit of '.$perOrganisation.' lesson drafts in 24 hours.'),
            default => null,
        };

        $dailyRemaining = min($daily - (int) $counts->by_connection, $perPerson - (int) $counts->by_issuer);
        $organisationRemaining = $perOrganisation - (int) $counts->by_organisation;

        return [
            'problem' => $problem,
            'drafts_remaining' => max(0, $isOrganisationKey || $organisationRemaining <= 0 ? min($dailyRemaining, $organisationRemaining) : $dailyRemaining),
            'open_draft_count' => (int) $counts->open_by_issuer,
        ];
    }

    /** Identifies equal lessons regardless of case, spacing and punctuation. */
    public static function contentSignature(AgentLessonData $lesson): string
    {
        return hash_hmac('sha256', json_encode([
            'lesson_content', $lesson->productId, $lesson->activityType, $lesson->outcomeKind,
            self::normalise($lesson->situation), self::normalise($lesson->whatHappened), self::normalise($lesson->takeaway),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function normalise(string $text): string
    {
        $folded = mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text);

        return trim((string) preg_replace('/[\p{P}\p{Z}\s]+/u', ' ', $folded)) ?: $folded;
    }
}
