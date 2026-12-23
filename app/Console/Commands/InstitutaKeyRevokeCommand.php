<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RevokeApiKeyAction;
use App\Models\ApiKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class InstitutaKeyRevokeCommand extends Command
{
    protected $signature = 'instituta:key:revoke {key : API key UUID}';

    protected $description = 'Revoke an API key';

    public function handle(RevokeApiKeyAction $revokeApiKey): int
    {
        $keyId = $this->argument('key');
        $key = Str::isUuid($keyId) ? ApiKey::query()->find($keyId) : null;

        if ($key === null) {
            $this->error('API key not found.');

            return self::FAILURE;
        }

        $revokeApiKey->execute($key);
        $this->info('API key revoked: '.$key->id);

        return self::SUCCESS;
    }
}
