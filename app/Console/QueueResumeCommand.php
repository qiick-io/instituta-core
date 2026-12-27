<?php

declare(strict_types=1);

namespace App\Console;

use Illuminate\Contracts\Queue\Factory;
use Illuminate\Queue\Console\ResumeCommand;
use Illuminate\Queue\Worker;

/** Refuses like Laravel's queue:pause while workers do not poll the pause signal, so nobody relies on it. */
final class QueueResumeCommand extends ResumeCommand
{
    public function handle(Factory $manager): int
    {
        if (! Worker::$pausable) {
            $this->components->error('Queue pausing is currently disabled: the workers do not read it. Stop the workers to halt processing.');

            return self::FAILURE;
        }

        return parent::handle($manager);
    }
}
