<?php

declare(strict_types=1);

use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * What would make excubia-app refuse the report's schedule inventory (HTTP 422 on a repeated task id).
 * excubia-core names a task by its description, else `artisan <command>` without arguments, else by a
 * normalised executable or `Closure`. Callbacks and shell commands must therefore carry a description, and
 * sha256(name NUL expression) must differ for every task.
 *
 * @param  list<Event>  $events
 * @return list<string>
 */
function excubiaScheduleProblems(array $events): array
{
    $artisanPrefix = ArtisanApplication::formatCommandString('');
    $problems = [];
    $taskIds = [];

    foreach ($events as $event) {
        $command = (string) $event->command;
        $isArtisan = $command !== '' && str_starts_with($command, $artisanPrefix);
        $name = is_string($event->description) && $event->description !== '' ? $event->description
            : ($isArtisan ? 'artisan '.strtok(ltrim(substr($command, strlen($artisanPrefix))), ' ') : null);

        if ($name === null) {
            $problems[] = 'unnamed: '.($command === '' ? 'callback' : $command);

            continue;
        }

        $taskId = hash('sha256', $name."\0".$event->expression);
        if (isset($taskIds[$taskId])) {
            $problems[] = 'repeated: '.$name.' '.$event->expression;
        }
        $taskIds[$taskId] = true;
    }

    return $problems;
}

it('gives every scheduled task its own named Excubia task id', function (): void {
    expect(excubiaScheduleProblems(app(Schedule::class)->events()))->toBe([]);
});

it('finds the schedules Excubia would refuse', function (): void {
    $schedule = new Schedule;
    $schedule->call(fn (): null => null)->hourly();
    $schedule->command('model:prune', ['--model' => ['A']])->daily();
    $schedule->command('model:prune', ['--model' => ['B']])->daily();
    $schedule->exec('/usr/bin/true')->daily();
    $schedule->exec('APP_ENV=production /usr/bin/true')->daily();
    $schedule->call(fn (): null => null)->everyMinute()->name('named');

    expect(excubiaScheduleProblems($schedule->events()))->toBe([
        'unnamed: callback',
        'repeated: artisan model:prune 0 0 * * *',
        'unnamed: /usr/bin/true',
        'unnamed: APP_ENV=production /usr/bin/true',
    ]);
});
