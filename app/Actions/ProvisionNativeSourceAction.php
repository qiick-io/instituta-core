<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/** Provisions the managed store inside the transaction that creates or reconciles its scope. */
final readonly class ProvisionNativeSourceAction
{
    public function __construct(private ActivityEventLoggerService $activity) {}

    public function execute(Organisation|Company|Product $scope, ?User $causer = null): Source
    {
        [$organisationId, $companyId, $productId, $scopeType] = match (true) {
            $scope instanceof Organisation => [$scope->id, null, null, ScopeTypeEnum::Organisation],
            $scope instanceof Company => [$scope->organisation_id, $scope->id, null, ScopeTypeEnum::Company],
            $scope instanceof Product => [
                ($scope->company ?? throw new LogicException('A product must belong to a company.'))->organisation_id,
                $scope->company_id,
                $scope->id,
                ScopeTypeEnum::Product,
            ],
        };

        $identity = [
            'organisation_id' => $organisationId,
            'company_id' => $companyId,
            'product_id' => $productId,
            'provider' => SourceProviderEnum::Native,
            'selection_key' => hash('sha256', SourceProviderEnum::Native->value),
        ];
        $attributes = [
            'scope_type' => $scopeType,
            'name' => 'Native store',
            'adapter' => SourceAdapterEnum::Markdown,
            'default_visibility' => VisibilityEnum::Internal,
            'trust_level' => TrustLevelEnum::Untrusted,
            'maximum_trust_level' => TrustLevelEnum::Untrusted,
            'is_shared' => false,
            'access_mode' => 'managed',
            'ingest_state' => 'active',
            'content_state' => 'visible',
        ];

        try {
            $source = Source::query()->useWritePdo()->firstOrCreate($identity, $attributes);
        } catch (UniqueConstraintViolationException $exception) {
            // A locking read sees the winning row even inside a repeatable-read snapshot.
            $source = Source::query()->where($identity)->lockForUpdate()->first() ?? throw $exception;
        }

        if ($source->wasRecentlyCreated) {
            $this->activity->sourceAdded($source, $causer);
        }

        return $source;
    }
}
