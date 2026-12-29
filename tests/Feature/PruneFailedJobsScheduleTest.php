<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('schedules failed-job pruning daily with a 7-day retention', function (): void {
    $pruneFailedJobs = collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => str_contains((string) $event->command, 'queue:prune-failed'));

    expect($pruneFailedJobs->command)->toContain('--hours=168')
        ->and($pruneFailedJobs->expression)->toBe('0 0 * * *')
        ->and($pruneFailedJobs->description)->toBe('queue:prune-failed')
        ->and($pruneFailedJobs->onOneServer)->toBeTrue()
        ->and($pruneFailedJobs->withoutOverlapping)->toBeTrue();
});
