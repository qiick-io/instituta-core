<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RotateVapidKeysAction;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** For a leaked or unreadable key pair (docs/runbooks/secrets.md). It never prints a key. */
#[AsCommand(name: 'instituta:rotate-push-keys')]
final class InstitutaRotatePushKeysCommand extends Command
{
    protected $signature = 'instituta:rotate-push-keys {--force : Do not ask for confirmation}';

    protected $description = 'Replace the keys for phone notifications and end every phone registration';

    public function handle(RotateVapidKeysAction $rotate): int
    {
        if (! $this->option('force') && ! $this->confirm('Every person must register their phone again. Continue?')) {
            return self::FAILURE;
        }

        $this->info('Push keys replaced. Phone registrations ended: '.$rotate->execute().'.');

        return self::SUCCESS;
    }
}
