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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Admits lesson drafts, from a signal or without one. Every method runs under the
 * organisation lock of the submission, so counts and duplicates hold under concurrent calls.
 */
final readonly class AgentLessonDraftIntakeService
{
    public const int MAX_OPEN_PER_SUBMITTER = 5;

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
     * Count a report whose text matches an open draft and return that draft. A draft the caller
     * cannot see is ignored, so the answer never reveals that one exists.
     */
    public function countDuplicate(PerimeterData $perimeter, ApiKey $key, Source $source, AgentLessonData $lesson, string $taskItemId, ?string $session, ?IdempotencyKeyData $binding): ?Proposal
    {
        // A report may share prose with another draft while citing a different evidence set.
        // The set can arrive in any order, but anchors and revisions must match exactly.
        $pins = static fn (array $evidence): array => collect($evidence)->mapWithKeys(
            static fn (array $pin): array => [$pin['item_id'] => [$pin['revision_id'], $pin['anchor'] ?? null]],
        )->sortKeys()->all();
        $incomingPins = $pins($lesson->evidence);
        $matches = AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $lesson->productId)->where('source_id', $source->id)
            ->where('content_signature', self::contentSignature($lesson))->where('expires_at', '>', now('UTC'))->get()
            ->filter(fn (AgentLesson $draft): bool => $draft->evidence !== null && $pins($draft->evidence) === $incomingPins);
        $matches = $this->lessons->readable($perimeter, $matches)->pluck('id', 'proposal_id');
        // The perimeter check is the costly part. Run it only for real matches.
        $proposal = $matches->isEmpty() ? null : Proposal::query()->useWritePdo()->visibleIn($perimeter, array_values(array_map(strval(...), $matches->keys()->all())))
            ->where('status', ProposalStatusEnum::Open)
            ->where('action', ProposalActionEnum::Create)->orderBy('proposals.id')->first();
        if ($proposal === null) {
            return null;
        }

        // Adding to someone else's draft needs the same live write access as opening one.
        $this->publishing->author($this->asSubmittedBy($proposal, $perimeter, $key), $source, null, $key);
        $this->recordOccurrence($matches[$proposal->id], $taskItemId, $key, $session);
        if ($binding !== null) {
            DB::table('agent_lesson_submissions')->insert([
                'proposal_id' => $proposal->id, 'api_key_id' => $key->id, 'created_at' => now('UTC'),
                'idempotency_key' => $binding->key, 'idempotency_fingerprint' => $binding->fingerprint,
            ]);
        }

        return $proposal;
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
            ->forceFill(['id' => $proposal->id, 'idempotency_fingerprint' => $submission->idempotency_fingerprint]);
    }

    private function asSubmittedBy(Proposal $proposal, PerimeterData $perimeter, ApiKey $key): Proposal
    {
        return $proposal->replicate()->forceFill(['proposed_by_principal_id' => $perimeter->principalId, 'api_key_id' => $key->id]);
    }

    public function recordDraft(string $proposalId, string $lessonId, string $taskItemId, ?ApiKey $key, ?string $session): void
    {
        DB::table('agent_lesson_submissions')->insert(['proposal_id' => $proposalId, 'created_at' => now('UTC')]);
        $this->recordOccurrence($lessonId, $taskItemId, $key, $session, isOrigin: true);
    }

    private function recordOccurrence(string $lessonId, string $taskItemId, ?ApiKey $key, ?string $session, bool $isOrigin = false): void
    {
        $occurrences = DB::table('agent_lesson_occurrences');
        if ((clone $occurrences)->where('lesson_id', $lessonId)->count() < self::MAX_OCCURRENCES) {
            $occurrences->insertOrIgnore([
                'lesson_id' => $lessonId, 'task_item_id' => $taskItemId, 'is_origin' => $isOrigin,
                'operator_key' => $this->cases->operatorKey($lessonId, $key?->created_by),
                'recorded_on' => now('UTC')->toDateString(), 'counted_on' => $isOrigin ? null : $this->cases->countedOn($lessonId, $session),
                'agent_session_id' => $session,
            ]);
        }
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
     * @return array{problem: string|null, drafts_remaining: int, open_drafts_remaining: int}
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
        [$perPerson, $perOrganisation] = app(AgentLessonSettingsService::class)->sharedDraftLimits($organisationId);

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
            (int) $counts->open_by_issuer >= self::MAX_OPEN_PER_SUBMITTER => 'The limit of '.self::MAX_OPEN_PER_SUBMITTER.' open lesson drafts for this product is reached. A person has to review some first.',
            (int) $counts->by_issuer >= $perPerson => $describe('The person who created this connection reached their share of '.$perPerson.' lesson drafts in 24 hours, across all their connections and products.'),
            (int) $counts->by_organisation >= $perOrganisation => $describe('The organisation reached its limit of '.$perOrganisation.' lesson drafts in 24 hours.'),
            default => null,
        };

        $dailyRemaining = min($daily - (int) $counts->by_connection, $perPerson - (int) $counts->by_issuer);
        $organisationRemaining = $perOrganisation - (int) $counts->by_organisation;

        return [
            'problem' => $problem,
            'drafts_remaining' => max(0, $isOrganisationKey || $organisationRemaining <= 0 ? min($dailyRemaining, $organisationRemaining) : $dailyRemaining),
            'open_drafts_remaining' => max(0, self::MAX_OPEN_PER_SUBMITTER - (int) $counts->open_by_issuer),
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
