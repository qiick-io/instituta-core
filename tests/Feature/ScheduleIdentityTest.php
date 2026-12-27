<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('gives every scheduled task a distinct name and expression for the Excubia schedule inventory', function (): void {
    // Excubia names a task by its description, else its command, else "Closure", and rejects a report with a repeated pair.
    $identities = collect(app(Schedule::class)->events())
        ->map(fn ($event): string => ($event->description ?: $event->command ?: 'Closure')."\0".$event->expression);

    expect($identities->duplicates()->all())->toBe([]);
});
