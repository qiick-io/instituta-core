<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Principal;
use App\Models\VaultVersion;
use App\Services\ContextFreezeService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'instituta:freeze')]
class InstitutaFreezeCommand extends Command
{
    protected $signature = 'instituta:freeze
        {vault : Vault version UUID}
        {--principal= : Principal UUID that freezes}
        {--reason= : Why the freeze was raised}
        {--company= : Optional company UUID scope}
        {--product= : Optional product UUID scope}';

    protected $description = 'Freeze a scope to a vault version (emergency pin)';

    public function handle(ContextFreezeService $freezes): int
    {
        $vaultId = $this->argument('vault');
        $vault = Str::isUuid($vaultId) ? VaultVersion::query()->find($vaultId) : null;
        if ($vault === null) {
            $this->error('Vault version not found.');

            return self::FAILURE;
        }

        $principalId = $this->option('principal');
        $reason = $this->option('reason');
        if (! is_string($principalId) || $principalId === '' || ! is_string($reason) || trim($reason) === '') {
            $this->error('--principal and --reason are required.');

            return self::FAILURE;
        }

        $principal = Str::isUuid($principalId) ? Principal::query()->find($principalId) : null;
        if ($principal === null) {
            $this->error('Principal not found.');

            return self::FAILURE;
        }

        $company = $this->option('company');
        $product = $this->option('product');

        if (($company !== null && $company !== '' && ! Str::isUuid($company))
            || ($product !== null && $product !== '' && ! Str::isUuid($product))) {
            $this->error('--company and --product must be UUIDs when supplied.');

            return self::FAILURE;
        }

        try {
            $freeze = $freezes->freeze(
                vault: $vault,
                principal: $principal,
                reason: $reason,
                companyId: is_string($company) && $company !== '' ? $company : null,
                productId: is_string($product) && $product !== '' ? $product : null,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Context frozen: '.$freeze->id);
        $this->line('vault: '.$freeze->vault_version_id);

        return self::SUCCESS;
    }
}
