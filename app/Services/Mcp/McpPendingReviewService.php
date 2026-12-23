<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Data\McpReviewActorData;
use App\Enums\GapReportStatusEnum;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Models\AgentLesson;
use App\Models\GapReport;
use App\Models\Proposal;
use App\Services\AgentLessonService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;

/**
 * How much waits for the person behind a key (#785). Each step takes a bounded page of the scope's
 * open records and checks it like the review list does: against the key, its creator, the whole
 * batch and the origin of a lesson. Only what passes counts, and a count stops one past the limit.
 * So a hidden record never changes a number, and nothing is kept between calls.
 */
final readonly class McpPendingReviewService
{
    public const int MAX_EXACT = 20;

    private const int PAGE = 100;

    /** Per count. When this many records are read and the count is still open, no number is given. */
    private const int MAX_PAGES = 10;

    /** Pages only start within this time. An agent waits for the context, not for these numbers. */
    private const int START_WINDOW_NANOSECONDS = 1_500_000_000;

    public function __construct(
        private McpReviewAccessService $access,
        private McpGapReviewService $gaps,
        private AgentLessonService $lessons,
    ) {}

    /**
     * @return array{proposals: int, lessons: int, gaps: int} Exact up to the limit, or one more.
     *
     * @throws McpDatabaseTimeoutException Instead of a number that is not proven.
     */
    public function counts(McpReviewActorData $actor): array
    {
        $deadline = hrtime(true) + self::START_WINDOW_NANOSECONDS;
        $entries = static fn (bool $isLesson): Builder => Proposal::query()->open()->reviewEntries()
            ->select(['id', 'batch_id', 'stable_key', 'created_at'])
            ->whereLike('path', AgentLessonService::PATH_PREFIX.'%', not: ! $isLesson);

        return [
            'proposals' => $this->count($actor, $entries(false), fn (Collection $page): int => $this->visibleToBoth($actor, $page)->count(), $deadline),
            'lessons' => $this->count($actor, $entries(true), fn (Collection $page): int => $this->countReadableLessons($actor, $this->visibleToBoth($actor, $page)), $deadline),
            'gaps' => $this->count(
                $actor, GapReport::query()->where('status', GapReportStatusEnum::Open)->select(['id', 'created_at']),
                fn (Collection $page): int => count($this->gaps->visibleIds($actor, array_values($page->map(static fn (stdClass $gapReport): string => $gapReport->id)->all()))), $deadline,
            ),
        ];
    }

    /**
     * @param  Builder<Proposal>|Builder<GapReport>  $open
     * @param  Closure(Collection<int, stdClass>): int  $countVisible
     */
    private function count(McpReviewActorData $actor, Builder $open, Closure $countVisible, int|float $deadline): int
    {
        $count = 0;
        $size = self::MAX_EXACT + 1;
        // These rows are not authorised yet. They follow the index of the review list and only name what to check.
        $open->useWritePdo()->where('scope_type', $actor->keyPerimeter->scopeType)->where('scope_id', $actor->keyPerimeter->scopeId)
            ->latest()->orderByDesc('id');
        $query = $open;

        for ($pages = 0; $pages < self::MAX_PAGES && hrtime(true) < $deadline; $pages++) {
            $page = (clone $query)->limit($size)->toBase()->get();
            $count += $page->isEmpty() ? 0 : $countVisible($page);
            $last = $page->last();
            if ($last === null || $page->count() < $size || $count > self::MAX_EXACT) {
                return min($count, self::MAX_EXACT + 1);
            }

            $createdAt = $last->created_at;
            $query = (clone $open)->where(static fn (Builder $older) => $older->where('created_at', '<', $createdAt)
                ->orWhere(static fn (Builder $tied) => $tied->where('created_at', $createdAt)->where('id', '<', $last->id)));
            $size = self::PAGE;
        }

        throw new McpDatabaseTimeoutException;
    }

    /**
     * @param  Collection<int, stdClass>  $page
     * @return Collection<int, stdClass>
     */
    private function visibleToBoth(McpReviewActorData $actor, Collection $page): Collection
    {
        $visible = static fn (PerimeterData $perimeter, Collection $entries): Collection => $entries->whereIn('id', $entries->isEmpty() ? [] : Proposal::query()
            ->visibleIn($perimeter)->whereKey($entries->pluck('id')->all())->pluck('id')->all())->values();
        $forKey = $visible($actor->keyPerimeter, $page);
        $entries = $this->access->asPerson($actor, static fn (PerimeterData $perimeter): Collection => $visible($perimeter, $forKey));
        $batchIds = array_values($entries->pluck('batch_id')->filter()->all());
        if ($batchIds === []) {
            return $entries;
        }

        // A batch is one decision: hiding one of its documents from either hides the entry.
        $documents = Proposal::query()->useWritePdo()->whereIn('batch_id', $batchIds)->toBase()->get(['id', 'batch_id']);
        $seenByKey = $visible($actor->keyPerimeter, $documents);
        $seen = $this->access->asPerson($actor, static fn (PerimeterData $perimeter): Collection => $visible($perimeter, $seenByKey))->countBy('batch_id');
        $sizes = $documents->countBy('batch_id');

        return $entries->filter(static fn (stdClass $entry): bool => $entry->batch_id === null || $seen->get($entry->batch_id) === $sizes->get($entry->batch_id))->values();
    }

    /**
     * A draft and a removal both carry the lesson ID as stable key.
     *
     * @param  Collection<int, stdClass>  $entries
     */
    private function countReadableLessons(McpReviewActorData $actor, Collection $entries): int
    {
        $ids = $entries->pluck('stable_key')->filter(static fn (string $key): bool => Str::isUuid($key));
        if ($ids->isEmpty()) {
            return 0;
        }

        $lessons = $this->lessons->readable($actor->keyPerimeter, AgentLesson::query()->useWritePdo()->whereKey($ids->unique()->all())->get()->toBase());
        $readable = $this->access->asPerson($actor, fn (PerimeterData $perimeter): Collection => $this->lessons->readable($perimeter, $lessons))->keyBy('id');

        return $entries->filter(static fn (stdClass $entry): bool => $readable->has($entry->stable_key))->count();
    }
}
