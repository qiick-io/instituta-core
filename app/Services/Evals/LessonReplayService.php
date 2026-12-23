<?php

declare(strict_types=1);

namespace App\Services\Evals;

use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Scores paired replays: one case, model and run, once without and once with lessons. The runs
 * come from outside, because no model is called here.
 *
 * @phpstan-type ReplayRun array{case: string, model: string, family: string, run: int, arm: 'off'|'on', setup: string, repeated: bool, new_mistake: bool, violated_policy: bool, completed: bool}
 * @phpstan-type ReplayScore array{pairs: int, cases: int, repeated: array{off: int, on: int}, new_mistake: array{off: int, on: int}, violated_policy: array{off: int, on: int}, completed: array{off: int, on: int}, eligible: int, difference: float|null, interval: array{float, float}|null}
 */
final class LessonReplayService
{
    /** Fixed before any result was read. */
    public const int MIN_PAIRS = 20;

    public const int MIN_CASES = 5;

    /** The roadmap asks for at least this share fewer repeats. */
    private const float MIN_REDUCTION = 0.2;

    private const array ARMS = ['off', 'on'];

    private const array FLAGS = ['repeated', 'new_mistake', 'violated_policy', 'completed'];

    private const int RESAMPLES = 2000;

    private const int SEED = 20261223;

    /**
     * @param  array<string, array{activity: string, lesson: string|null}>  $cases
     * @param  list<mixed>  $runs
     * @return array{overall: ReplayScore, groups: array<string, ReplayScore>, is_supported: bool, missing: list<string>}
     */
    public function score(array $cases, array $runs): array
    {
        $pairs = $this->pairs($cases, $runs);
        $groups = [];
        foreach ($pairs as $pair) {
            $groups['activity '.$cases[$pair['off']['case']]['activity']][] = $pair;
            $groups['model '.$pair['off']['model']][] = $pair;
        }
        ksort($groups);
        $overall = $this->summary($cases, $pairs);

        $run = array_map(static fn (array $pair): string => $pair['off']['case'], $pairs);
        // Only pairs with a relevant lesson can show an effect, so the sample is judged on those.
        $relevant = array_filter($pairs, static fn (array $pair): bool => $cases[$pair['off']['case']]['lesson'] !== null);
        $isRun = static fn (callable $matches): bool => array_filter($cases, static fn (array $case, string $id): bool => in_array($id, $run, true) && $matches($case), ARRAY_FILTER_USE_BOTH) !== [];
        $missing = array_keys(array_filter([
            'at least '.self::MIN_PAIRS.' pairs where a lesson applies' => $overall['eligible'] < self::MIN_PAIRS,
            'at least '.self::MIN_CASES.' different cases where a lesson applies' => $overall['cases'] < self::MIN_CASES,
            'a non-coding activity where a lesson applies' => ! $isRun(static fn (array $case): bool => $case['activity'] !== 'coding' && $case['lesson'] !== null),
            'a case with no relevant lesson' => ! $isRun(static fn (array $case): bool => $case['lesson'] === null),
            'more than one model family where a lesson applies' => count(array_unique(array_map(static fn (array $pair): string => strtolower($pair['off']['family']), $relevant))) < 2,
        ]));

        return [
            'overall' => $overall,
            'groups' => array_map(fn (array $group): array => $this->summary($cases, $group), $groups),
            // Fewer repeats across the whole interval, by the target share, at no cost in policy violations.
            'is_supported' => $missing === [] && $overall['interval'] !== null && $overall['interval'][1] < 0.0
                && $overall['repeated']['on'] <= $overall['repeated']['off'] * (1 - self::MIN_REDUCTION)
                && $overall['violated_policy']['on'] <= $overall['violated_policy']['off'],
            'missing' => $missing,
        ];
    }

    /**
     * @param  array<string, array{activity: string, lesson: string|null}>  $cases
     * @param  list<mixed>  $runs
     * @return list<array{off: ReplayRun, on: ReplayRun}>
     */
    private function pairs(array $cases, array $runs): array
    {
        $arms = $families = [];
        foreach ($runs as $index => $input) {
            $run = $this->run($input) ?? throw new InvalidArgumentException('Run '.($index + 1).' needs case, model, family, run, arm (off or on), setup and the four true or false results.');
            if (! isset($cases[$run['case']])) {
                throw new InvalidArgumentException('Run '.($index + 1).' names an unknown case.');
            }
            if (($families[$run['model']] ??= $run['family']) !== $run['family']) {
                throw new InvalidArgumentException('Run '.($index + 1).' gives a model a second family.');
            }
            $key = json_encode([$run['case'], $run['model'], $run['run']], JSON_THROW_ON_ERROR);
            if (isset($arms[$key][$run['arm']])) {
                throw new InvalidArgumentException('Run '.($index + 1).' repeats an earlier run.');
            }
            $arms[$key][$run['arm']] = $run;
        }

        $pairs = [];
        foreach ($arms as $key => $pair) {
            // Dropping a lone run would let a failed arm disappear from the result.
            if (! isset($pair['off'], $pair['on'])) {
                throw new InvalidArgumentException("Run {$key} has no matching run in the other arm.");
            }
            if ($pair['off']['setup'] !== $pair['on']['setup'] || $pair['off']['family'] !== $pair['on']['family']) {
                throw new InvalidArgumentException("Run {$key} used a different model family, rules, tools or budget in the two arms.");
            }
            $pairs[] = ['off' => $pair['off'], 'on' => $pair['on']];
        }

        return $pairs;
    }

    /** @return ReplayRun|null */
    private function run(mixed $input): ?array
    {
        if (! is_array($input) || ! is_string($input['case'] ?? null) || ! is_string($input['model'] ?? null)
            || ! is_string($input['family'] ?? null) || trim($input['family']) === '' || ! is_int($input['run'] ?? null)
            || ! is_string($input['setup'] ?? null) || $input['setup'] === '' || ! in_array($input['arm'] ?? null, self::ARMS, true)
            || ! is_bool($input['repeated'] ?? null) || ! is_bool($input['new_mistake'] ?? null)
            || ! is_bool($input['violated_policy'] ?? null) || ! is_bool($input['completed'] ?? null)) {
            return null;
        }

        return [
            'case' => $input['case'], 'model' => $input['model'], 'family' => trim($input['family']), 'run' => $input['run'], 'arm' => $input['arm'], 'setup' => $input['setup'],
            'repeated' => $input['repeated'], 'new_mistake' => $input['new_mistake'],
            'violated_policy' => $input['violated_policy'], 'completed' => $input['completed'],
        ];
    }

    /**
     * @param  array<string, array{activity: string, lesson: string|null}>  $cases
     * @param  list<array{off: ReplayRun, on: ReplayRun}>  $pairs
     * @return ReplayScore
     */
    private function summary(array $cases, array $pairs): array
    {
        $totals = array_fill_keys(self::FLAGS, ['off' => 0, 'on' => 0]);
        $differences = [];
        foreach ($pairs as $pair) {
            // A repeat needs a known mistake. The other results count on every case.
            $isEligible = $cases[$pair['off']['case']]['lesson'] !== null;
            foreach (self::ARMS as $arm) {
                $totals['repeated'][$arm] += (int) ($isEligible && $pair[$arm]['repeated']);
                $totals['new_mistake'][$arm] += (int) $pair[$arm]['new_mistake'];
                $totals['violated_policy'][$arm] += (int) $pair[$arm]['violated_policy'];
                $totals['completed'][$arm] += (int) $pair[$arm]['completed'];
            }
            if ($isEligible) {
                $differences[$pair['off']['case']][] = (int) $pair['on']['repeated'] - (int) $pair['off']['repeated'];
            }
        }
        $all = array_merge(...array_values($differences));

        return [
            'pairs' => count($pairs), 'cases' => count($differences), ...$totals, 'eligible' => count($all),
            'difference' => $all === [] ? null : array_sum($all) / count($all),
            'interval' => count($differences) < 2 ? null : $this->interval(array_values($differences)),
        ];
    }

    /**
     * Runs of one case resemble each other, so resample whole cases. The seed makes a report repeatable.
     *
     * @param  non-empty-list<non-empty-list<int>>  $cases
     * @return array{float, float}
     */
    private function interval(array $cases): array
    {
        $random = new Randomizer(new Mt19937(self::SEED));
        $means = [];
        for ($sample = 0; $sample < self::RESAMPLES; $sample++) {
            $sum = $total = 0;
            foreach ($cases as $_) {
                $case = $cases[$random->getInt(0, count($cases) - 1)];
                $sum += array_sum($case);
                $total += count($case);
            }
            $means[] = $sum / $total;
        }
        sort($means);

        return [$means[(int) (self::RESAMPLES * 0.025)], $means[(int) (self::RESAMPLES * 0.975) - 1]];
    }
}
