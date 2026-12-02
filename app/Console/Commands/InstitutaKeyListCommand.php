<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApiKey;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class InstitutaKeyListCommand extends Command
{
    protected $signature = 'instituta:key:list {principal : Principal UUID}';

    protected $description = 'List API keys for a principal (never shows the hash or plain secret)';

    public function handle(ApiKeyIssuerService $issuer, BrainRequestScopeService $scopes, BrainPerimeterQueryService $perimeters): int
    {
        $credential = $issuer->verifiedConsoleCredential();

        if ($credential === null || $credential->owner_principal_id !== $this->argument('principal')) {
            $this->error('Principal not found.');

            return self::FAILURE;
        }

        try {
            $perimeter = $scopes->fromApiKey($credential);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return app(BrainPerimeterActorResolverService::class)->forConsoleCredential($credential, function () use ($perimeters, $perimeter, $credential): int {
            $keys = $perimeters->restrict(ApiKey::query(), $perimeter)
                ->where('owner_principal_id', $credential->owner_principal_id)->latest()->get();

            return $this->showKeys($keys);
        });
    }

    /** @param Collection<int, ApiKey> $keys */
    private function showKeys(Collection $keys): int
    {
        $rows = $keys->map(static fn (ApiKey $key): array => [
            $key->id,
            $key->name,
            $key->key_prefix,
            $key->scope_type->value,
            $key->scope_id,
            $key->role->value,
            $key->max_visibility->value,
            $key->revoked_at?->toIso8601String() ?? '-',
            $key->expires_at?->toIso8601String() ?? '-',
        ])->all();

        $this->table(
            ['id', 'name', 'key_prefix', 'scope_type', 'scope_id', 'role', 'max_visibility', 'revoked_at', 'expires_at'],
            $rows,
        );

        return self::SUCCESS;
    }
}
