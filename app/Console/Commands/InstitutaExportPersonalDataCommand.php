<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PersonalDataExportService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The operator's answer to an access or portability request (fleet F37, GDPR Art. 15 / 20) for a
 * person who cannot sign in: the same document as Settings → Profile → Export my data, printed as
 * JSON on stdout for the operator to redirect into a file. Audited like the profile export.
 */
#[AsCommand(name: 'instituta:export-personal-data')]
class InstitutaExportPersonalDataCommand extends Command
{
    protected $signature = 'instituta:export-personal-data {user : The email or public id of the user}';

    protected $description = 'Export one user\'s personal data as JSON (GDPR access and portability)';

    public function handle(PersonalDataExportService $exports): int
    {
        $identifier = (string) $this->argument('user');
        $user = User::query()->where('public_id', $identifier)->orWhere('email', mb_strtolower(trim($identifier)))->first();

        if (! $user instanceof User) {
            $this->components->error('No such user.');

            return self::FAILURE;
        }

        $this->output->writeln(json_encode($exports->export($user, 'cli'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
