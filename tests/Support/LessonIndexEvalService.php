<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Brain\Data\SearchQueryData;
use App\Models\AgentLesson;
use App\Services\AgentLessonRecallService;
use App\Services\AgentLessonService;
use Closure;
use RuntimeException;

/** Export blinded selector inputs alongside a focused replay of the published-lesson benchmark. */
final class LessonIndexEvalService
{
    private const PREFILTER_LIMIT = 25;

    private const READ_BATCH_LIMIT = 20;

    /** @var array<string, string> */
    private array $idsByLabel = [];

    /** @var array<string, array<string, string>> */
    private array $readableByScope = [];

    /** @param array<string, AgentLesson> $approved */
    public function __construct(private readonly string $dataset, private readonly array $approved)
    {
        $labels = array_keys($approved);
        usort($labels, static fn (string $left, string $right): int => hash('sha256', $left) <=> hash('sha256', $right));

        foreach ($labels as $position => $label) {
            $this->idsByLabel[$label] = sprintf('L%02d', $position + 1);
        }
    }

    public static function isEnabled(): bool
    {
        return getenv('INSTITUTA_LESSON_INDEX_EVAL_OUTPUT') !== false;
    }

    /**
     * Use the real exact-read gate for metadata visibility. The tests make no approval or access changes
     * during a dataset replay, so the exact-read result can be cached for each reader, product and activity.
     *
     * @param  list<string>  $primed  Lesson UUIDs sent during a follow-up session's opening call.
     * @param  list<string>  $expected  Dataset lesson labels.
     * @param  list<string>  $lexical  Lesson UUIDs delivered for this call.
     * @param  Closure(list<array{item: string, anchor: string}>): list<array<string, mixed>>  $readSections
     */
    public function record(
        string $task, ?string $focus, string $scope, ?string $productId, ?string $activity,
        array $primed, array $expected, array $lexical, Closure $readSections,
    ): void {
        if (! isset($this->readableByScope[$scope])) {
            $candidates = [];

            foreach ($this->idsByLabel as $label => $id) {
                $lesson = $this->approved[$label];

                if (($productId === null || $productId === $lesson->product_id)
                    && ($activity === null || $activity === $lesson->activity_type)) {
                    $candidates[$id] = $lesson;
                }
            }

            $requests = array_values(array_map(static fn (AgentLesson $lesson): array => [
                'item' => $lesson->item_id, 'anchor' => AgentLessonService::ANCHOR,
            ], $candidates));
            $sections = [];
            foreach (array_chunk($requests, self::READ_BATCH_LIMIT) as $batch) {
                $sections += array_column($readSections($batch), 'section', 'item');
            }

            $index = [];
            foreach ($candidates as $id => $lesson) {
                if (isset($sections[$lesson->item_id])) {
                    $title = strtok($lesson->takeaway, "\r\n");
                    $index[$id] = self::oneLine((string) $title).' | '.self::oneLine($lesson->situation);
                }
            }

            $this->readableByScope[$scope] = $index;
        }

        $index = $this->readableByScope[$scope];
        $idsByUuid = [];
        foreach ($this->approved as $label => $lesson) {
            $idsByUuid[$lesson->id] = $this->idsByLabel[$label];
        }

        foreach ($primed as $delivered) {
            unset($index[$idsByUuid[$delivered]]);
        }

        $prefiltered = self::prefilter($focus ?? $task, $index);
        $input = ['task' => $task, 'focus' => $focus, 'index' => $index, 'prefiltered' => $prefiltered];
        $row = ['dataset' => $this->dataset, 'input' => $input, 'primed' => count($primed)];

        if (getenv('INSTITUTA_LESSON_INDEX_EVAL_MODE') === 'score') {
            $row['expected'] = array_map(fn (string $label): string => $this->idsByLabel[$label], $expected);
            $row['lexical'] = array_map(static fn (string $id): string => $idsByUuid[$id], $lexical);

            if (array_diff($row['lexical'], array_keys($index)) !== []) {
                throw new RuntimeException('An actual lexical delivery is missing from the eligible index.');
            }
        }

        file_put_contents((string) getenv('INSTITUTA_LESSON_INDEX_EVAL_OUTPUT'), json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Take the best 25 eligible lines by distinct word-prefix overlap without applying the delivery threshold.
     * Keep the original display order and use it to settle ties, including zero-overlap candidates.
     *
     * @param  array<string, string>  $index
     * @return array<string, string>
     */
    public static function prefilter(string $query, array $index): array
    {
        if (count($index) <= self::PREFILTER_LIMIT) {
            return $index;
        }

        $queryTerms = self::terms($query);
        $scores = array_map(static fn (string $line): int => count(array_intersect($queryTerms, self::terms($line))), $index);
        arsort($scores, SORT_NUMERIC);

        return array_intersect_key($index, array_slice($scores, 0, self::PREFILTER_LIMIT, true));
    }

    /** @return list<string> */
    private static function terms(string $text): array
    {
        return array_values(array_unique(array_map(SearchQueryData::wordPrefix(...), AgentLessonRecallService::matchingTerms($text))));
    }
}
