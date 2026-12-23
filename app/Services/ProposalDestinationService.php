<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use RuntimeException;

/** Resolves the exact-scope destination once, before a create proposal can be stored. */
final readonly class ProposalDestinationService
{
    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private GitSourceSyncService $git,
        private ResolveGitAuthService $auth,
        private PerimeterScopeColumnsService $scopeColumns,
    ) {}

    public function forCreate(PerimeterData $perimeter, ProposeBrainChangeData $payload, string $organisationId, ?string $companyId, ?string $productId): Source
    {
        $sources = Source::query()->useWritePdo()
            ->where('organisation_id', $organisationId)
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('scope_type', $perimeter->scopeType)
            ->where('ingest_state', 'active');

        if ($payload->sourceId !== null) {
            return $this->checked($sources, $payload->sourceId, $perimeter, $payload);
        }

        if ($payload->target !== 'native') {
            $candidateId = null;
            foreach ((clone $sources)->syncable()->lazyById() as $candidate) {
                if (! $this->allowsCreate($perimeter, $payload, $candidate) || ! $this->canWriteRepository($candidate)) {
                    continue;
                }

                if ($candidateId !== null) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'More than one writable source is available. Pass source_id.');
                }

                $candidateId = $candidate->id;
            }

            if ($candidateId !== null) {
                return $this->checked($sources, $candidateId, $perimeter, $payload);
            }
        }

        $nativeId = $sources->where('provider', SourceProviderEnum::Native)
            ->where('selection_key', hash('sha256', SourceProviderEnum::Native->value))->value('id');

        return $this->checked($sources, $nativeId, $perimeter, $payload);
    }

    /** Whether a create at this path would reach the native store of the scope, at the visibility it would get. */
    public function allowsNativeCreate(PerimeterData $perimeter, string $path): bool
    {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
        $source = Source::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('company_id', $companyId)->where('product_id', $productId)->where('scope_type', $perimeter->scopeType)
            ->where('provider', SourceProviderEnum::Native)->where('selection_key', hash('sha256', SourceProviderEnum::Native->value))
            ->where('ingest_state', 'active')->where('content_state', 'visible')->first();

        return $source !== null && $this->allowsCreate($perimeter, new ProposeBrainChangeData(
            action: ProposalActionEnum::Create, stableKey: '', title: '', path: $path, area: null, body: null, sourceId: null, target: 'native',
        ), $source);
    }

    /** @param Builder<Source> $sources */
    private function checked(Builder $sources, ?string $sourceId, PerimeterData $perimeter, ProposeBrainChangeData $payload): Source
    {
        $source = $sourceId === null ? null : $sources->lockForUpdate()->find($sourceId);

        if ($source === null || ! $this->allowsCreate($perimeter, $payload, $source)) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'No writable source is available for this destination.');
        }

        $canWrite = $source->getRawOriginal('provider') === SourceProviderEnum::Native->value
            ? $source->getRawOriginal('content_state') === 'visible'
            : $this->canWriteRepository($source);

        if (! $canWrite) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'No writable source is available for this destination.');
        }

        return $source;
    }

    private function allowsCreate(PerimeterData $perimeter, ProposeBrainChangeData $payload, Source $source): bool
    {
        $isNative = $source->getRawOriginal('provider') === SourceProviderEnum::Native->value;

        return $this->perimeters->allowsLocation(
            $perimeter, BrainResourceRegistryService::WRITE, $payload->areaFor($isNative), $payload->pathFor($isNative), $source->default_visibility, $source->id,
        );
    }

    private function canWriteRepository(Source $source): bool
    {
        $provider = SourceProviderEnum::tryFrom($source->getRawOriginal('provider'));
        if ($provider === SourceProviderEnum::Local) {
            return $source->local_path !== null && $source->local_path !== '';
        }

        if (! in_array($provider, [SourceProviderEnum::Git, SourceProviderEnum::Github], true)) {
            return false;
        }

        try {
            $remote = $this->git->validateRemote($source->remote_url);
            $credential = $this->auth->credentialForSource($source, $remote['host']);

            return $credential !== null && ! $credential->is_read_only;
        } catch (InvalidArgumentException|RuntimeException) {
            return false;
        }
    }
}
