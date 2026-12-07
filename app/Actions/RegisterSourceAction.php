<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\SourceFormData;
use App\Jobs\SyncSourceJob;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\DenylistGuardService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourceRegistryService;

/** Registers a repository from the human UI and queues its first import. */
final readonly class RegisterSourceAction
{
    public function __construct(
        private SourceRegistryService $registry,
        private PerimeterScopeColumnsService $scopeColumns,
        private DenylistGuardService $denylist,
        private SourceCredentialRequirementService $credentialRequirement,
    ) {}

    /** The worker must see the registered source before it starts importing content. */
    public function execute(PerimeterData $perimeter, SourceFormData $form): Source
    {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
        $organisation = Organisation::query()->findOrFail($organisationId);
        $this->denylist->assertAllowed($form->name, $form->remoteUrl, $form->localPath);
        $this->credentialRequirement->validate($form, $organisation->id);

        $source = $this->registry->add(
            organisation: $organisation,
            name: $form->name,
            provider: $form->provider,
            remoteUrl: $form->remoteUrl,
            localPath: $form->localPath,
            ref: $form->ref,
            path: $form->path,
            adapter: $form->adapter,
            defaultVisibility: $form->defaultVisibility,
            isShared: $form->isShared,
            scopeType: $perimeter->scopeType,
            companyId: $companyId,
            productId: $productId,
            syncIntervalMinutes: $form->syncIntervalMinutes,
            gitCredentialId: $form->gitCredentialId,
        );

        SyncSourceJob::dispatch($source->id)->afterCommit();

        return $source;
    }
}
