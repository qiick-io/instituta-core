<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ItemStatusEnum;
use App\Models\AgentLesson;
use App\Models\Item;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes only cases whose task and all pinned evidence remain readable.
 *
 * @phpstan-type CasePin array{item_id: string, revision_id: string, anchor?: string, title: string}
 * @phpstan-type ReviewCase array{task_item_id: string, title: string, signal: string|null, evidence: list<CasePin>|null}
 * @phpstan-type ScoredCase array{task_item_id: string, title: string, signal: string|null, evidence: list<CasePin>|null, operator_key: string|null}
 */
final readonly class AgentLessonReviewCaseService
{
    private const int APPROVAL_PIN_BATCH_SIZE = 150;

    public function __construct(private AgentLessonEvidenceService $evidence, private ProposalTextScanService $scan) {}

    /**
     * @param  list<ReviewCase>  $cases
     * @return list<array{title: string, href: string, signal: string|null, evidence: list<array{title: string, href: string}>}>
     */
    public function forBrowser(array $cases): array
    {
        $link = static fn (string $id): string => route('explorer.show', ['item' => $id], absolute: false);

        return array_map(static fn (array $case): array => [
            'title' => $case['title'], 'href' => $link($case['task_item_id']), 'signal' => $case['signal'],
            'evidence' => array_map(static fn (array $pin): array => [
                'title' => $pin['title'], 'href' => $link($pin['item_id']),
            ], $case['evidence'] ?? []),
        ], $cases);
    }

    /**
     * Strip private scoring inputs before hashing or returning a review preview.
     *
     * @param  list<ScoredCase>  $cases
     * @return list<ReviewCase>
     */
    public static function forPreview(array $cases): array
    {
        return array_map(static fn (array $case): array => [
            'task_item_id' => $case['task_item_id'], 'title' => $case['title'],
            'signal' => $case['signal'], 'evidence' => $case['evidence'],
        ], $cases);
    }

    /**
     * @param  Collection<array-key, AgentLesson>  $drafts  Drafts from one organisation.
     * @return array<string, list<ScoredCase>> By lesson ID.
     */
    public function visible(PerimeterData $perimeter, Collection $drafts): array
    {
        if ($drafts->isEmpty()) {
            return [];
        }

        $rows = DB::table('agent_lesson_occurrences')->useWritePdo()->whereIn('lesson_id', $drafts->pluck('id'))
            ->orderByDesc('is_origin')->orderBy('recorded_on')->orderBy('task_item_id')->get(['lesson_id', 'task_item_id', 'signal', 'evidence', 'operator_key']);
        $tasks = Item::query()->withinPerimeter($perimeter)->where('status', ItemStatusEnum::Active)
            ->whereIn('items.id', $rows->pluck('task_item_id')->unique())->pluck('title', 'id');
        $rows = $rows->filter(static fn (\stdClass $row): bool => $tasks->has($row->task_item_id));
        $pins = $rows->whereNotNull('evidence')->map(fn (\stdClass $row): array => $this->pins((string) $row->evidence))->all();
        $evidence = $this->evidence->readableSets($pins, $drafts->firstOrFail()->organisation_id, $perimeter);

        $cases = [];
        foreach ($rows as $position => $row) {
            $records = $evidence[$position] ?? null;
            if ($row->evidence !== null && $records === null) {
                continue;
            }

            $cases[$row->lesson_id][] = [
                'task_item_id' => $row->task_item_id,
                'title' => $this->scan->visible($tasks[$row->task_item_id]),
                'signal' => $row->signal,
                'operator_key' => $row->operator_key,
                'evidence' => $records === null ? null : array_map(fn (array $pin): array => [
                    ...$pin, 'title' => $this->scan->visible($pin['title']),
                ], $records),
            ];
        }

        return $cases;
    }

    /**
     * Check the pins sealed at approval without applying the recipient's perimeter or returning their contents.
     *
     * @param  Collection<int, AgentLesson>  $lessons  Lessons of one organisation.
     * @return array<string, list<array{task_item_id: string, evidence: list<array{item_id: string, revision_id: string, anchor?: string}>}>>
     */
    public function validApprovalCases(Collection $lessons): array
    {
        if ($lessons->isEmpty()) {
            return [];
        }

        $rows = DB::table('agent_lesson_occurrences')->useWritePdo()->whereIn('lesson_id', $lessons->pluck('id'))
            ->where('is_approval_evidence', true)->whereNotNull('evidence')->get(['lesson_id', 'task_item_id', 'evidence']);
        $organisationId = $lessons->firstOrFail()->organisation_id;
        $valid = [];
        foreach (array_chunk($rows->all(), self::APPROVAL_PIN_BATCH_SIZE) as $batch) {
            $pins = array_map(fn (\stdClass $row): array => $this->pins($row->evidence), $batch);
            $validKeys = array_flip($this->evidence->validSetKeys($pins, $organisationId));
            foreach (array_intersect_key($batch, $validKeys) as $position => $row) {
                $valid[$row->lesson_id][] = ['task_item_id' => $row->task_item_id, 'evidence' => $pins[$position]];
            }
        }

        return $valid;
    }

    /** @param list<string> $taskIds The pins included in the review that just passed step-up. */
    public function markApprovalEvidence(string $lessonId, array $taskIds): void
    {
        $rows = DB::table('agent_lesson_occurrences')->where('lesson_id', $lessonId);
        (clone $rows)->where('is_approval_evidence', true)->whereNotIn('task_item_id', $taskIds)->update(['is_approval_evidence' => false]);
        if ($taskIds !== []) {
            $rows->whereIn('task_item_id', $taskIds)->update(['is_approval_evidence' => true]);
        }
    }

    /** @return list<array{item_id: string, revision_id: string, anchor?: string}> */
    private function pins(string $stored): array
    {
        $records = json_decode($stored, true);
        if (! is_array($records) || ! array_is_list($records)) {
            return [];
        }

        $pins = [];
        foreach ($records as $record) {
            if (! is_array($record) || ! is_string($record['item_id'] ?? null) || ! is_string($record['revision_id'] ?? null)) {
                return [];
            }

            $pins[] = [
                'item_id' => $record['item_id'], 'revision_id' => $record['revision_id'],
                ...(is_string($record['anchor'] ?? null) ? ['anchor' => $record['anchor']] : []),
            ];
        }

        return $pins;
    }
}
