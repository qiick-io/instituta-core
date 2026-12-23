<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Evals\LessonReplayService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\Yaml\Yaml;

/**
 * Scores the paired replay results of the fictional lesson cases.
 *
 * @phpstan-import-type ReplayScore from LessonReplayService
 */
final class InstitutaLessonReplayCommand extends Command
{
    protected $signature = 'instituta:lesson-replay {results : JSON file with the paired runs}';

    protected $description = 'Compare matched tasks with and without lessons from recorded replay runs';

    public function handle(LessonReplayService $replays): int
    {
        $path = $this->argument('results');
        /** @var array{cases: array<string, array{activity: string, lesson: string|null}>} $dataset */
        $dataset = Yaml::parseFile(base_path('evals/datasets/lesson-replay.yaml'));
        try {
            $runs = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : null;
            if (! is_array($runs) || ! array_is_list($runs) || $runs === []) {
                throw new InvalidArgumentException('The file must hold a JSON list of runs.');
            }
            $result = $replays->score($dataset['cases'], $runs);
        } catch (JsonException|InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = [$this->row('All', $result['overall'])];
        foreach ($result['groups'] as $label => $score) {
            $rows[] = $this->row(ucfirst($label), $score);
        }
        $this->table(['Group', 'Pairs', 'Repeats off / on', 'Change in points (95% interval)', 'New mistakes off / on', 'Policy violations off / on', 'Completed off / on'], $rows);
        $this->line(match (true) {
            $result['missing'] !== [] => 'No conclusion yet. The sample needs '.implode(', ', $result['missing']).'.',
            $result['is_supported'] => 'At least 20% fewer repeats with lessons in these replays, with no more policy violations. Weigh the new mistakes too.',
            default => 'These replays do not show 20% fewer repeats with lessons.',
        });

        return self::SUCCESS;
    }

    /**
     * @param  ReplayScore  $score
     * @return list<string|int>
     */
    private function row(string $label, array $score): array
    {
        $change = $score['difference'] === null ? '-' : sprintf('%+.0f', $score['difference'] * 100)
            .($score['interval'] === null ? '' : sprintf(' (%+.0f to %+.0f)', $score['interval'][0] * 100, $score['interval'][1] * 100));

        return [
            $label, $score['pairs'], "{$score['repeated']['off']} / {$score['repeated']['on']} of {$score['eligible']}", $change,
            "{$score['new_mistake']['off']} / {$score['new_mistake']['on']}",
            "{$score['violated_policy']['off']} / {$score['violated_policy']['on']}",
            "{$score['completed']['off']} / {$score['completed']['on']}",
        ];
    }
}
