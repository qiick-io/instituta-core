<?php

declare(strict_types=1);

use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The task id excubia-core sends in the report's schedule inventory: sha256(name NUL expression), where the name is
 * the description, else `artisan <command>` without arguments, else the executable's file name, else `Closure`.
 */
function excubiaScheduleTaskId(Event $event): string
{
    $artisanPrefix = ArtisanApplication::formatCommandString('');
    $command = (string) $event->command;
    $name = match (true) {
        is_string($event->description) && $event->description !== '' => $event->description,
        $command === '' => 'Closure',
        str_starts_with($command, $artisanPrefix) => 'artisan '.strtok(ltrim(substr($command, strlen($artisanPrefix))), ' '),
        default => basename(str_replace('\\', '/', (string) strtok(ltrim($command), ' '))),
    };

    return hash('sha256', $name."\0".$event->expression);
}

it('names every scheduled closure', function (): void {
    $unnamed = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => $event instanceof CallbackEvent && in_array($event->description, [null, ''], true));

    expect($unnamed)->toBeEmpty();
});

it('gives every scheduled task its own Excubia task id', function (): void {
    // excubia-app refuses the whole report (HTTP 422) when two schedule entries share a task id.
    $taskIds = collect(app(Schedule::class)->events())->map(excubiaScheduleTaskId(...));

    expect($taskIds->duplicates()->all())->toBe([]);
});
