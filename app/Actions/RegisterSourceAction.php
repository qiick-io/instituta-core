<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\TrustLevelEnum;
use App\Data\InitialSourcePolicyData;
use App\Data\SourceFormData;
use App\Data\SourcePersonalDataConfirmationData;
use App\Data\SourceTrustConfirmationData;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\DenylistGuardService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourcePathService;
use App\Services\SourceRegistryService;
use Illuminate\Support\Facades\DB;

/** Registers a repository from the human UI and queues its first import. */
final readonly class RegisterSourceAction
{
    public function __construct(
        private SourceRegistryService $registry,
        private PerimeterScopeColumnsService $scopeColumns,
        private DenylistGuardService $denylist,
        private SourceCredentialRequirementService $credentialRequirement,
        private SetSourceTrustAction $setTrust,
        private SetSourcePersonalDataAction $setPersonalData,
    ) {}

    /** The worker must see the registered source before it starts importing content. */
    public function execute(PerimeterData $perimeter, SourceFormData $form, ?InitialSourcePolicyData $policy = null): Source
    {
        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
        $organisation = Organisation::query()->findOrFail($organisationId);
        $this->denylist->assertAllowed($form->name, $form->remoteUrl, $form->localPath);

        if ($form->provider !== SourceProviderEnum::Local) {
            // The canonical repository check runs before any request to the Git host.
            app(SourcePathService::class)->assertNetworkRemote($form->remoteUrl);
        }

        $this->credentialRequirement->validate($form, $organisation->id);

        return DB::transaction(function () use ($organisation, $companyId, $productId, $perimeter, $form, $policy): Source {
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

            if ($policy !== null && $policy->trust !== TrustLevelEnum::Untrusted) {
                $source->refresh();
                $this->setTrust->execute($source, $policy->trust, new SourceTrustConfirmationData(
                    $policy->actor,
                    $source->trustConfigurationFingerprint(),
                    isConfirmed: true,
                    hasConfirmedPassword: $policy->hasConfirmedPassword,
                    sourceName: $policy->sourceNameConfirmation,
                ), shouldQueuePromotion: false);
            }

            if ($policy?->allowsPersonalData) {
                $source->refresh();
                $this->setPersonalData->execute($source, new SourcePersonalDataConfirmationData(
                    $policy->actor,
                    allowsPersonalData: true,
                    fingerprint: $source->personalDataConfigurationFingerprint(),
                ));
            }

            app(QueueSourceSyncAction::class)->execute($source);

            return $source;
        });
    }
}
