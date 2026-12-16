<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\InitialSourcePolicyData;
use App\Data\SourceFormData;
use App\Data\SourcePersonalDataConfirmationData;
use App\Data\SourceTrustConfirmationData;
use App\Enums\SourceProviderEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\DenylistGuardService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceCredentialRequirementService;
use App\Services\SourcePathService;
use App\Services\SourceRegistryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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
    public function execute(PerimeterData $perimeter, SourceFormData $form, ?InitialSourcePolicyData $policy = null, ?User $actor = null): Source
    {
        $disclosureActor = $policy->actor ?? $actor;
        $isShared = $form->isShared ?? false;
        $changesDisclosure = $isShared || $form->defaultVisibility !== VisibilityEnum::Internal;
        if ($changesDisclosure) {
            abort_unless($disclosureActor !== null && $perimeter->canReadPersonalData(), 403);
            Gate::forUser($disclosureActor)->authorize('manageDisclosure', Source::class);
        }
        if ($isShared && $perimeter->scopeType !== ScopeTypeEnum::Company) {
            throw ValidationException::withMessages(['is_shared' => __('sources.share_company_only')]);
        }

        [$organisationId, $companyId, $productId] = $this->scopeColumns->columnsFor($perimeter);
        $organisation = Organisation::query()->findOrFail($organisationId);
        $this->denylist->assertAllowed($form->name, $form->remoteUrl, $form->localPath);

        if ($form->provider !== SourceProviderEnum::Local) {
            // The canonical repository check runs before any request to the Git host.
            app(SourcePathService::class)->assertNetworkRemote($form->remoteUrl);
        }

        $this->credentialRequirement->validate($form, $organisation->id);

        return DB::transaction(function () use ($organisation, $companyId, $productId, $perimeter, $form, $policy, $isShared, $changesDisclosure, $disclosureActor): Source {
            Organisation::query()->sharedLock()->findOrFail($organisation->id);
            if ($isShared) {
                app(ResetLegacySourceSharingAction::class)->execute();
            }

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
                isShared: $isShared,
                scopeType: $perimeter->scopeType,
                companyId: $companyId,
                productId: $productId,
                syncIntervalMinutes: $form->syncIntervalMinutes,
                gitCredentialId: $form->gitCredentialId,
            );

            if ($changesDisclosure) {
                app(ActivityEventLoggerService::class)->sourceDisclosureChanged($source, VisibilityEnum::Internal, false, $disclosureActor);
            }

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
