<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceRegistryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ValueError;

class InstitutaSourceAddCommand extends Command
{
    protected $signature = 'instituta:source:add
        {name : Source display name}
        {--organisation= : Organisation UUID}
        {--provider=local : local|git|github}
        {--remote-url= : Git / GitHub remote URL}
        {--local-path= : Absolute local path}
        {--ref=main : Branch or tag ref}
        {--path= : Optional subpath inside the repo}
        {--adapter=instituta : instituta|basic-memory|shadcn-registry|markdown}
        {--visibility=internal : public|internal|restricted}
        {--shared : Mark as org-level shared source}
        {--scope-type=organisation : organisation|company|product}
        {--company-id= : Company UUID when scoped}
        {--product-id= : Product UUID when scoped}
        {--sync-interval= : Minutes between scheduled syncs (default 15 for git/github, off for local; 0 = off)}';

    protected $description = 'Register a read-only ingest source (denylist enforced)';

    public function handle(SourceRegistryService $registry): int
    {
        $organisationId = $this->option('organisation');
        if (! is_string($organisationId) || $organisationId === '') {
            $this->error('--organisation is required.');

            return self::FAILURE;
        }

        $organisation = Str::isUuid($organisationId) ? Organisation::query()->find($organisationId) : null;
        if ($organisation === null) {
            $this->error('Organisation not found.');

            return self::FAILURE;
        }

        try {
            if ($this->option('shared') || $this->option('visibility') !== VisibilityEnum::Internal->value) {
                $this->error('Change source sharing or visibility from Sources settings in the web application.');

                return self::FAILURE;
            }

            $provider = SourceProviderEnum::from((string) $this->option('provider'));
            $scopeType = ScopeTypeEnum::from((string) $this->option('scope-type'));
            $companyId = $this->stringOption('company-id');
            $productId = $this->stringOption('product-id');

            if (($companyId !== null && ! Str::isUuid($companyId)) || ($productId !== null && ! Str::isUuid($productId))) {
                $this->error('--company-id and --product-id must be UUIDs when supplied.');

                return self::FAILURE;
            }

            if ($provider === SourceProviderEnum::Local && ! $this->canRegisterLocal($organisation, $scopeType, $companyId, $productId)) {
                $this->error('Set INSTITUTA_API_KEY to an instance super-admin credential for this organisation.');

                return self::FAILURE;
            }

            $source = $registry->add(
                organisation: $organisation,
                name: (string) $this->argument('name'),
                provider: $provider,
                remoteUrl: $this->stringOption('remote-url'),
                localPath: $this->stringOption('local-path'),
                ref: $this->stringOption('ref') ?? 'main',
                path: $this->stringOption('path'),
                adapter: SourceAdapterEnum::from((string) $this->option('adapter')),
                scopeType: $scopeType,
                companyId: $companyId,
                productId: $productId,
                syncIntervalMinutes: $this->syncIntervalOption(),
                shouldQueueInitialSync: true,
            );
        } catch (DenylistHitException|InvalidArgumentException|ValueError $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Source registered.');
        $this->line('id: '.$source->id);
        $this->line('provider: '.$source->provider->value);
        $this->line('name: '.$source->name);

        return self::SUCCESS;
    }

    private function canRegisterLocal(Organisation $organisation, ScopeTypeEnum $scopeType, ?string $companyId, ?string $productId): bool
    {
        $credential = app(ApiKeyIssuerService::class)->verifiedConsoleCredential();
        $actor = $credential?->principal?->user;

        if ($credential === null || $credential->scope_type !== ScopeTypeEnum::Organisation || $credential->scope_id !== $organisation->id
            || ! $actor instanceof User || ! Gate::forUser($actor)->allows('registerLocal', Source::class)) {
            return false;
        }

        $scopeId = match ($scopeType) {
            ScopeTypeEnum::Organisation => $organisation->id,
            ScopeTypeEnum::Company => $companyId,
            ScopeTypeEnum::Product => $productId,
        };

        if ($scopeId === null || app(PerimeterScopeColumnsService::class)->forScope($scopeType, $scopeId) !== [$organisation->id, $companyId, $productId]) {
            return false;
        }

        $perimeter = app(BrainRequestScopeService::class)->fromApiKey($credential);

        return app(BrainPerimeterActorResolverService::class)->forConsoleCredential($credential, fn (): bool => app(BrainPerimeterQueryService::class)
            ->allowsLocation($perimeter, BrainResourceRegistryService::EXPORT, null, '', VisibilityEnum::Restricted));
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Null keeps the provider default; 0 turns scheduled syncs off.
     */
    private function syncIntervalOption(): ?int
    {
        $value = $this->stringOption('sync-interval');

        if ($value === null) {
            return null;
        }

        if (! ctype_digit($value)) {
            throw new InvalidArgumentException('--sync-interval must be a whole number of minutes.');
        }

        return (int) $value;
    }
}
