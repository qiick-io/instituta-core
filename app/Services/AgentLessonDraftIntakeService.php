<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\AgentLessonData;
use App\Data\AgentLessonSignalData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Admits lesson drafts that an agent created from a signal. Every method runs under the
 * organisation lock of the submission, so counts and duplicates hold under concurrent calls.
 */
final readonly class AgentLessonDraftIntakeService
{
    public const int MAX_DAILY_PER_SUBMITTER = 3;

    public const int MAX_OPEN_PER_SUBMITTER = 5;

    public const int MAX_DAILY_PER_ORGANISATION = 20;

    public const int MAX_OCCURRENCES = 100;

    public function __construct(private AgentLessonService $lessons, private NativePublishingPolicyService $publishing) {}

    public function assertEnabled(Source $source, AgentLessonData $lesson, AgentLessonSignalData $signal): void
    {
        if (! $this->lessons->isEnabled($source->organisation_id, $lesson->productId, $signal->signal->settingKey())) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Lesson drafts from this signal are off for the product.');
        }
    }

    /**
     * Count a report whose text matches an open draft and return that draft. A draft the caller
     * cannot see is ignored, so the answer never reveals that one exists.
     */
    public function countDuplicate(PerimeterData $perimeter, ApiKey $key, Source $source, AgentLessonData $lesson, AgentLessonSignalData $signal): ?Proposal
    {
        $matches = AgentLesson::query()->useWritePdo()
            ->where('organisation_id', $source->organisation_id)->where('product_id', $lesson->productId)->where('source_id', $source->id)
            ->where('content_signature', self::contentSignature($lesson))->where('expires_at', '>', now('UTC'))->pluck('id', 'proposal_id');
        // The perimeter check is the costly part. Run it only for real matches.
        $proposal = $matches->isEmpty() ? null : Proposal::query()->useWritePdo()->visibleIn($perimeter)
            ->whereIn('proposals.id', $matches->keys())->where('status', ProposalStatusEnum::Open)
            ->where('action', ProposalActionEnum::Create)->orderBy('proposals.id')->first();
        if ($proposal === null) {
            return null;
        }

        // Adding to someone else's draft needs the same live write access as opening one.
        $attempt = $proposal->replicate()->forceFill(['proposed_by_principal_id' => $perimeter->principalId, 'api_key_id' => $key->id]);
        $this->publishing->author($attempt, $source, null, $key);
        $this->recordOccurrence($matches[$proposal->id], $signal);

        return $proposal;
    }

    public function recordOccurrence(string $lessonId, AgentLessonSignalData $signal): void
    {
        $occurrences = DB::table('agent_lesson_occurrences');
        if ((clone $occurrences)->where('lesson_id', $lessonId)->count() < self::MAX_OCCURRENCES) {
            $occurrences->insertOrIgnore(['lesson_id' => $lessonId, 'occurrence_hash' => $signal->occurrenceHash]);
        }
    }

    /**
     * Bound what automation can put in front of a reviewer. Lessons submitted by hand count
     * towards the limits and are never refused by them.
     */
    public function assertCapacity(PerimeterData $perimeter, ApiKey $key, Source $source): void
    {
        $lessons = Proposal::query()->useWritePdo()->where('organisation_id', $source->organisation_id)
            ->where('action', ProposalActionEnum::Create)->whereLike('path', AgentLessonService::PATH_PREFIX.'%')
            ->whereIn('source_id', Source::query()->where('organisation_id', $source->organisation_id)->where('provider', SourceProviderEnum::Native)->select('id'));
        // Another key or agent of the same issuer shares the allowance.
        $submitted = (clone $lessons)->where(fn ($query) => $query->where('proposed_by_principal_id', $perimeter->principalId)
            ->when($key->created_by !== null, fn ($query) => $query->orWhereIn('api_key_id', ApiKey::query()->where('created_by', $key->created_by)->select('id'))));
        $since = now()->subDay();

        if ((clone $submitted)->where('created_at', '>', $since)->count() >= self::MAX_DAILY_PER_SUBMITTER
            || $submitted->where('status', ProposalStatusEnum::Open)->count() >= self::MAX_OPEN_PER_SUBMITTER
            || $lessons->where('created_at', '>', $since)->count() >= self::MAX_DAILY_PER_ORGANISATION) {
            throw new ContractException(ContractErrorCodeEnum::QuotaExceeded, 'The limit for automatic lesson drafts is reached. Continue the task and leave the lesson for a later one.');
        }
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
