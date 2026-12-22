<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\Activity;
use App\Models\AgentLesson;
use App\Models\Item;
use App\Models\Proposal;
use App\Models\Setting;
use App\Models\Source;
use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Owns the reserved native lesson location, exact product pilot and reviewed payload. */
final readonly class AgentLessonService
{
    public const string PATH_PREFIX = 'agent-lessons/';

    public const string ANCHOR = 'lesson';

    public const string TITLE = 'Agent lesson';

    public const string SHELL = '# Lesson';

    public const string GROUP = 'agent_lessons';

    public const string CAPTURE_ENABLED = 'is_agent_lesson_capture_enabled';

    public const string RECALL_ENABLED = 'is_agent_lesson_recall_enabled';

    public const string DAILY_DRAFT_LIMIT = 'agent_lesson_daily_draft_limit';

    public const int DEFAULT_DAILY_DRAFT_LIMIT = 3;

    public function __construct(private ProposalContentScreeningService $screening) {}

    public static function isReservedPath(string $path): bool
    {
        return str_starts_with(strtolower($path), self::PATH_PREFIX);
    }

    public static function path(string $id): string
    {
        return self::PATH_PREFIX.$id.'.md';
    }

    public function assertCaptureScope(PerimeterData $perimeter, Source $source, AgentLessonData $data): void
    {
        if ($perimeter->scopeType !== ScopeTypeEnum::Product || $perimeter->scopeId !== $data->productId) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Lessons require the exact opted-in product scope.');
        }

        $this->assertPilot($source, $data->productId);
    }

    /** Match a removal to the precise published lesson, never a draft or an unrelated item. */
    public function forRevision(string $organisationId, string $sourceId, string $stableKey, ?string $revisionId): ?AgentLesson
    {
        if ($revisionId === null || ! Str::isUuid($stableKey)) {
            return null;
        }

        return AgentLesson::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('source_id', $sourceId)->where('native_revision_id', $revisionId)->whereNotNull('item_id')->find($stableKey);
    }

    public function forProposal(Proposal $proposal): ?AgentLesson
    {
        return AgentLesson::query()->useWritePdo()->where('proposal_id', $proposal->id)
            ->where('organisation_id', $proposal->organisation_id)->where('source_id', $proposal->source_id)->first();
    }

    public function screen(#[\SensitiveParameter] AgentLessonData $data): void
    {
        $fields = [$data->situation, $data->whatHappened, $data->takeaway];
        $this->screening->assertSafe($fields);
        $this->screening->assertNoInlineCredentials($fields);
    }

    /** Apply current screening to prose approved on an earlier version. */
    public function isSafeForRecall(AgentLesson $lesson): bool
    {
        $fields = [$lesson->situation, $lesson->what_happened, $lesson->takeaway];
        try {
            foreach ($fields as $field) {
                if (AgentLessonData::plainText($field) !== $field) {
                    return false;
                }
            }
            $this->screening->assertSafe($fields);
            $this->screening->assertNoInlineCredentials($fields);
        } catch (ContractException) {
            return false;
        }

        return true;
    }

    /**
     * A lesson drafted from a task record is visible only to those who may read that record now.
     * Without the record nobody can be checked, so the lesson is withheld.
     *
     * @param  Collection<int, AgentLesson>  $lessons
     * @return Collection<int, AgentLesson>
     */
    public function readable(PerimeterData $perimeter, Collection $lessons): Collection
    {
        $drafted = $lessons->whereNotNull('draft_signal')->pluck('id');
        $origins = $drafted->isEmpty() ? collect() : DB::table('agent_lesson_occurrences')->useWritePdo()
            ->whereIn('lesson_id', $drafted)->where('is_origin', true)->pluck('task_item_id', 'lesson_id');
        $items = $origins->isEmpty() ? collect() : Item::query()->withinPerimeter($perimeter)
            ->whereIn('items.id', $origins->unique()->values())->pluck('items.id')->flip();

        return $lessons->filter(fn (AgentLesson $lesson): bool => $lesson->draft_signal === null || $items->has($origins->get($lesson->id, '')))->values();
    }

    public function isReadable(PerimeterData $perimeter, AgentLesson $lesson): bool
    {
        return $this->readable($perimeter, new Collection([$lesson]))->isNotEmpty();
    }

    /** The task record was deleted, so the text can only be discarded. */
    public function isOriginGone(AgentLesson $lesson): bool
    {
        return $lesson->draft_signal !== null
            && ! DB::table('agent_lesson_occurrences')->useWritePdo()->where('lesson_id', $lesson->id)->where('is_origin', true)->exists();
    }

    /** @return array{activity_type: string, outcome_kind: string, situation: string, what_happened: string, takeaway: string, scope: array{product_id: string}, expires_at: string, review_hash: string} */
    public function review(AgentLesson $lesson): array
    {
        $fields = [
            'activity_type' => $lesson->activity_type,
            'outcome_kind' => $lesson->outcome_kind,
            'situation' => $lesson->situation,
            'what_happened' => $lesson->what_happened,
            'takeaway' => $lesson->takeaway,
            'scope' => $lesson->scope,
            'expires_at' => $lesson->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        $binding = [
            $lesson->id, $lesson->proposal_id, $lesson->organisation_id, $lesson->product_id, $lesson->source_id, $fields,
        ];
        if ($lesson->suspended_at !== null) {
            $binding[] = $lesson->native_revision_id;
            $binding[] = $lesson->suspended_at->getTimestamp();
            // The audit row distinguishes suspensions committed in the same second.
            $binding[] = Activity::query()->useWritePdo()->where('organisation_id', $lesson->organisation_id)
                ->where('subject_type', (new Proposal)->getMorphClass())->where('subject_id', $lesson->proposal_id)
                ->where('event', 'lesson.recall_suspended')->latest('id')->value('public_id');
        }

        return [...$fields, 'review_hash' => hash_hmac('sha256', json_encode($binding, JSON_THROW_ON_ERROR), (string) config('app.key'))];
    }

    /** Recheck the approved bytes and their binding under the publication transaction's locks. */
    public function forPublication(Proposal $proposal, Source $source, ?string $reviewerId, ?string $reviewHash): ?AgentLesson
    {
        if (! self::isReservedPath($proposal->path)) {
            return null;
        }

        if ($proposal->action === ProposalActionEnum::Delete && $proposal->path === self::path($proposal->stable_key) && $proposal->batch_id === null
            && $proposal->status === ProposalStatusEnum::Open && $reviewerId !== null
            && app(InstitutaStepUpService::class)->allowsBrowserSession(request())) {
            $lesson = $this->forRevision($proposal->organisation_id, $source->id, $proposal->stable_key, $proposal->base_revision_id);
            if ($lesson !== null) {
                return $lesson;
            }
        }

        $lesson = $this->forProposal($proposal);
        if ($lesson === null || $reviewerId === null || $reviewHash === null
            || ! app(InstitutaStepUpService::class)->allowsBrowserSession(request()) || $proposal->status !== ProposalStatusEnum::Open
            || $proposal->action !== ProposalActionEnum::Create || $proposal->batch_id !== null
            || $proposal->scope_type !== ScopeTypeEnum::Product || $proposal->scope_id !== $lesson->product_id
            || $proposal->product_id !== $lesson->product_id || $proposal->stable_key !== $lesson->id
            || $proposal->path !== self::path($lesson->id) || $proposal->body !== self::SHELL
            || $proposal->title !== self::TITLE || $proposal->frontmatter_changes !== null
            || $lesson->item_id !== null || $lesson->native_revision_id !== null) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Publishing a lesson requires explicit web review of its draft.');
        }

        $this->assertPilot($source, $lesson->product_id);
        $this->assertReviewedContent($lesson, $reviewHash);

        return $lesson;
    }

    /** Publication and re-approval both validate the exact displayed bytes under the write lock. */
    public function assertReviewedContent(AgentLesson $lesson, ?string $reviewHash): void
    {
        $review = $this->review($lesson);
        if ($reviewHash === null || ! hash_equals($review['review_hash'], $reviewHash)) {
            throw new ContractException(ContractErrorCodeEnum::StaleBase, 'The lesson changed. Reload the review before approving it.');
        }

        unset($review['review_hash']);
        $data = AgentLessonData::fromInput(['kind' => 'lesson', ...$review]);
        if ($data->productId !== $lesson->product_id || $data->situation !== $lesson->situation
            || $data->whatHappened !== $lesson->what_happened || $data->takeaway !== $lesson->takeaway) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The stored lesson is no longer valid.');
        }
        $data->assertLiveExpiry();
        $this->screen($data);
    }

    /** Use the primary so a product opt-out takes effect on the next request. */
    public function isEnabled(string $organisationId, string $productId, string $key): bool
    {
        return $this->setting($organisationId, $productId, $key) === true;
    }

    public function dailyDraftLimit(string $organisationId, string $productId): int
    {
        $limit = $this->setting($organisationId, $productId, self::DAILY_DRAFT_LIMIT);

        return is_int($limit) ? $limit : self::DEFAULT_DAILY_DRAFT_LIMIT;
    }

    private function setting(string $organisationId, string $productId, string $key): mixed
    {
        return Setting::query()->useWritePdo()
            ->where('scope', ScopeTypeEnum::Product->value)->where('scope_id', $productId)
            ->where('organisation_id', $organisationId)->where('group', self::GROUP)->where('key', $key)
            ->first(['value'])?->value;
    }

    private function assertPilot(Source $source, string $productId): void
    {
        if ($source->provider !== SourceProviderEnum::Native || $source->product_id !== $productId
            || $source->scope_type !== ScopeTypeEnum::Product || $source->scope_rewrite_id !== null
            || ! $this->isEnabled($source->organisation_id, $productId, self::CAPTURE_ENABLED)) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'Lessons require the exact opted-in product scope.');
        }
    }
}
