<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SetupTokenService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Gives the server operator a one-time link to create the first owner in the browser. */
#[AsCommand(name: 'instituta:setup-link')]
class SetupLinkCommand extends Command
{
    protected $signature = 'instituta:setup-link';

    protected $description = 'Print a one-time link to create the first owner at /setup';

    public function handle(SetupTokenService $setupTokens): int
    {
        $token = $setupTokens->issue();

        if ($token === null) {
            $this->error('The first-run wizard is closed because an account already exists.');

            return self::FAILURE;
        }

        $this->line(route('setup.show').'#token='.$token);
        $this->line('Open this link within one hour. It works once.');

        return self::SUCCESS;
    }
}
