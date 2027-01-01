<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\AgentLesson;
use App\Services\AgentLessonService;
use Closure;
use Illuminate\Support\Facades\DB;

/** Replays the frozen choices from PR #1056 through MCP, without running a model. */
final class LessonIndexReplayService
{
    /** @var array<string, AgentLesson> */
    private array $lessonsBySelectorId = [];

    /** @var list<array{I: list<string>}> */
    private array $choices;

    private int $position = 0;

    /** @param array<string, AgentLesson> $approved */
    public function __construct(string $dataset, array $approved)
    {
        $fixtures = json_decode((string) file_get_contents(__DIR__.'/../../evals/fixtures/lesson-index-selection/selections.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->choices = $fixtures[$dataset]['selections'];
        $labels = array_keys($approved);
        usort($labels, static fn (string $left, string $right): int => hash('sha256', $left) <=> hash('sha256', $right));
        foreach ($labels as $index => $label) {
            $this->lessonsBySelectorId[sprintf('L%02d', $index + 1)] = $approved[$label];
        }
    }

    /**
     * The fake selects only an offered UUID. Read it through the same endpoint a client uses.
     *
     * @param  array<string, mixed>  $answer
     * @param  Closure(list<array{item: string, anchor: string}>): list<array<string, mixed>>  $read
     * @return list<string>
     */
    public function deliver(array $answer, Closure $read): array
    {
        $choices = $this->choices[$this->position++]['I'];
        $lexical = array_column($answer['lessons'], 'lesson_id');
        if ($lexical !== []) {
            expect($answer)->not->toHaveKey('lesson_index');

            return $lexical;
        }

        $offered = array_map(static fn (string $line): string => explode(' ', $line, 2)[0], $answer['lesson_index']['lines'] ?? []);
        $sections = [];
        $deliveries = [];
        foreach ($choices as $choice) {
            $lesson = $this->lessonsBySelectorId[$choice];
            expect(in_array($lesson->item_id, $offered, true))->toBeTrue("Frozen choice {$choice} was not offered on call {$this->position}.");
            $sections[] = ['item' => $lesson->item_id, 'anchor' => AgentLessonService::ANCHOR];
            $deliveries[] = $lesson->id;
        }
        if ($sections !== []) {
            expect(array_column(array_column($read($sections), 'section'), 'id'))->toBe(array_column($sections, 'item'));
            expect(DB::table('agent_lesson_deliveries')->where('agent_session_id', $answer['session'])->whereIn('lesson_id', $deliveries)->count())
                ->toBe(count($deliveries));
        }

        return $deliveries;
    }

    public function assertComplete(): void
    {
        expect($this->position)->toBe(count($this->choices));
    }
}
