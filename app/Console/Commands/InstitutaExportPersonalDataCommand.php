<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Brain\Enums\VisibilityEnum;
use App\Models\Principal;
use App\Models\User;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\PersonalDataExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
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
    private const int OUTPUT_CHUNK_BYTES = 65536;

    protected $signature = 'instituta:export-personal-data {user : The email or public id of the user}';

    protected $description = 'Export one user\'s personal data as JSON (GDPR access and portability)';

    public function handle(PersonalDataExportService $exports): int
    {
        $credential = app(ApiKeyIssuerService::class)->verifiedConsoleCredential();
        $actor = $credential?->principal?->user;
        $ceiling = $credential?->ceiling_principal_id === null ? null : Principal::query()->useWritePdo()->find($credential->ceiling_principal_id);

        if ($credential === null || ! $actor instanceof User || $ceiling === null
            || ! app(EffectivePermissionResolverService::class)->isSuperAdmin($actor)
            || ! app(BrainGrantService::class)->isOwnerEquivalent($ceiling)) {
            $this->components->error('An owner-equivalent instance super-admin credential is required.');

            return self::FAILURE;
        }

        try {
            $perimeter = app(BrainRequestScopeService::class)->fromApiKey($credential);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return app(BrainPerimeterActorResolverService::class)->forConsoleCredential($credential, function () use ($perimeter, $exports, $actor): int {
            if (! app(BrainPerimeterQueryService::class)->allowsLocation($perimeter, BrainResourceRegistryService::EXPORT, null, '', VisibilityEnum::Restricted)) {
                $this->components->error('The credential may no longer export data.');

                return self::FAILURE;
            }

            return $this->export($exports, $actor);
        });
    }

    private function export(PersonalDataExportService $exports, User $actor): int
    {
        $identifier = (string) $this->argument('user');
        $user = User::query()->useWritePdo()->where(Str::isUuid($identifier) ? 'public_id' : 'email', mb_strtolower(trim($identifier)))->first();

        if (! $user instanceof User) {
            $this->components->error('No such user.');

            return self::FAILURE;
        }

        $stream = $exports->export($user, 'cli', $actor);
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::OUTPUT_CHUNK_BYTES);
                if ($chunk === false) {
                    $this->components->error('Could not read the staged export.');

                    return self::FAILURE;
                }

                $this->output->write($chunk, false, OutputInterface::OUTPUT_RAW);
            }
        } finally {
            fclose($stream);
        }

        $this->output->newLine();

        return self::SUCCESS;
    }
}
