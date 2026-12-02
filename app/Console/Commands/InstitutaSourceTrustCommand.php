<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SetSourceTrustAction;
use App\Brain\Enums\TrustLevelEnum;
use App\Models\Source;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Operator command to grant or withdraw a source's maximum instruction trust. */
final class InstitutaSourceTrustCommand extends Command
{
    protected $signature = 'instituta:source-trust {source : Source UUID} {level : untrusted|reference|authoritative}';

    protected $description = 'Set the maximum trust level permitted for a source';

    public function handle(SetSourceTrustAction $setTrust): int
    {
        $reference = (string) $this->argument('source');
        $level = TrustLevelEnum::tryFrom((string) $this->argument('level'));
        $source = Str::isUuid($reference) ? Source::query()->find($reference) : null;

        if ($level === null || $source === null) {
            $this->error('Provide an existing source UUID and untrusted, reference, or authoritative.');

            return self::FAILURE;
        }

        $setTrust->execute($source, $level);
        $this->info('Source trust ceiling updated.');

        return self::SUCCESS;
    }
}
