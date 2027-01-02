<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AgentLessonEffectService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Reports repeated mistakes per eligible follow-up task for a product. It has no breakdown by person. */
final class InstitutaLessonEffectCommand extends Command
{
    private const int TARGET_CHANGE = -20;

    protected $signature = 'instituta:lesson-effect {product : Product UUID}';

    protected $description = 'Compare repeated mistakes before and after each lesson of one product, and show how lessons end';

    public function handle(AgentLessonEffectService $effects): int
    {
        $productId = $this->argument('product');
        if (! Str::isUuid($productId) || ! Product::query()->whereKey($productId)->exists()) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        $effect = $effects->forProduct($productId);
        $this->table(['Lesson', 'Activity', 'Before', 'After', 'New mistakes', 'Deliveries'], array_map(fn (array $lesson): array => [
            $lesson['id'], $lesson['activity'], $lesson['before'] === null ? 'no baseline' : $this->rate($lesson['before']), $this->rate($lesson['after']),
            $lesson['new_mistakes'], $lesson['deliveries'],
        ], $effect['lessons']));

        $shown = count($effect['lessons']);
        if ($shown < $effect['lessons_total']) {
            $this->line("Showing {$shown} of {$effect['lessons_total']} lessons.");
        }

        ['before' => $before, 'after' => $after, 'lessons' => $count] = $effect['pooled'];
        $this->line("Pooled over {$count} lessons with enough tasks. Before: {$this->rate($before)}. After: {$this->rate($after)}.");
        $this->line($count === 0 || $before['repeats'] === 0
            ? 'No comparison yet: it needs a repeat before approval and '.AgentLessonEffectService::MIN_TASKS.' tasks on each side.'
            : sprintf('Change: %+.0f%%. The target is %d%% or lower. Tasks are not matched here, so confirm it with paired replays.',
                ($after['repeats'] / $after['tasks'] / ($before['repeats'] / $before['tasks']) - 1) * 100, self::TARGET_CHANGE));
        $this->line("Repeats are reported by agents and reviewers, so a change in reporting changes the rate. A repeat counts only with a session whose task names the activity. Today is still incomplete. {$effect['tasks']['with_activity']} of {$effect['tasks']['all']} tasks name an activity. The others are left out.");

        $this->table(['Repeats after approval', 'Count'], [
            ['Lesson delivered before (wording or compliance)', $effect['delivery']['delivered_before']],
            ['Lesson delivered after', $effect['delivery']['delivered_after']],
            ['Lesson not delivered (recall)', $effect['delivery']['not_delivered']],
            ['Unknown', $effect['delivery']['unknown']],
        ]);
        ['before' => $first, 'repeats' => $repeats, 'tasks' => $known] = $effect['delivered_before'];
        $this->line($known < AgentLessonEffectService::MIN_TASKS
            ? 'Share delivered before the repeat: insufficient data.'
            : sprintf('Share delivered before the repeat: %.0f%% of %d repeats in %d tasks.', $first / $repeats * 100, $repeats, $known));
        $this->table(['State', 'Lessons'], array_map(static fn (string $state, int $total): array => [str_replace('_', ' ', $state), $total], array_keys($effect['states']), $effect['states']));
        ['eligible' => $eligible, 'ended' => $ended, 'waiting' => $waiting] = $effect['endings'];
        $this->line('Lessons with three or more cases that ended as a rule or a fix within '.AgentLessonEffectService::ENDING_DAYS." days: {$ended} of {$eligible}. Still inside that time: {$waiting}.");

        return self::SUCCESS;
    }

    /** @param array{repeats: int, tasks: int} $window */
    private function rate(array $window): string
    {
        $counts = "{$window['repeats']} of {$window['tasks']} tasks";
        if ($window['tasks'] < AgentLessonEffectService::MIN_TASKS) {
            return $counts.' (insufficient data)';
        }
        [$low, $high] = AgentLessonEffectService::interval($window['repeats'], $window['tasks']);

        return sprintf('%s, %.1f%% (95%% interval %.1f to %.1f)', $counts, $window['repeats'] / $window['tasks'] * 100, $low * 100, $high * 100);
    }
}
