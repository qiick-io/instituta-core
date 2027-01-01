<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\PurgeSourceDependenciesAction;
use App\Actions\RevokeApiKeyAction;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Enums\CompanyKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Erases a client company subtree after export (case 8): index, replay, keys.
 */
final class ClientErasureService
{
    private const int GAP_REPORT_CHUNK = 1000;

    private const int NOTIFICATION_CHUNK = 1000;

    public function __construct(
        private readonly ActivityEventLoggerService $activity,
        private readonly RevokeApiKeyAction $revokeApiKey,
        private readonly PrincipalLifecycleService $principals,
        private readonly ClientOffboardingInventoryService $inventory,
        private readonly PurgeSourceDependenciesAction $purgeSourceDependencies,
    ) {}

    /**
     * @return array{request: OffboardingRequest, deleted_items: int, revoked_keys: int}
     *
     * @throws InvalidArgumentException|Throwable
     */
    public function erase(OffboardingRequest $request, ?User $causer = null): array
    {
        $company = $request->company;

        if (! $company instanceof Company) {
            $company = Company::query()->findOrFail($request->company_id);
        }

        if ($company->kind !== CompanyKindEnum::Client) {
            throw new InvalidArgumentException('Only client companies can be erased.');
        }

        if ($request->status !== OffboardingStatusEnum::Exported) {
            throw new InvalidArgumentException('Offboarding request must be exported before erase.');
        }

        $productIds = Product::query()
            ->where('company_id', $company->id)
            ->pluck('id')
            ->all();

        /** @var list<string> $productIds */
        $productIds = array_values($productIds);

        $deletedItems = 0;
        $revokedKeys = 0;

        DB::transaction(function () use (
            $request,
            $company,
            $productIds,
            $causer,
            &$deletedItems,
            &$revokedKeys,
        ): void {
            // The credential rows the revocations and deactivations below touch, first and in the global
            // lock order (CredentialLockService, #379), before the organisation and request rows.
            $this->lockCredentials($company->organisation_id, $company->id, $productIds);
            Organisation::query()->lockForUpdate()->findOrFail($company->organisation_id);
            $this->inventory->assertNoPendingSourceMoves($company->organisation_id);
            $request = OffboardingRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== OffboardingStatusEnum::Exported) {
                throw new InvalidArgumentException('Offboarding request must be exported before erase.');
            }

            $sources = $this->inventory->forClient(Source::query(), $company);
            $lockedSources = (clone $sources)->orderBy('id')->lockForUpdate()->get();

            $itemQuery = $this->inventory->forClient(Item::query(), $company);
            $items = (clone $itemQuery)->get(['id', 'content_hash', 'updated_at']);
            $this->inventory->assertExportCovers($request, $company, $items);

            $this->deleteContractCalls($company->id, $productIds);
            $this->eraseUsage($company->organisation_id, $company->id, $productIds);
            $this->invalidateAgentSessions($company->id, $productIds);
            $revokedKeys = $this->revokeScopedKeys($company->id, $productIds, $causer);
            $this->deactivateScopedAgentPrincipals($company->organisation_id, $company->id, $productIds, $causer);

            $deletedItems = $items->count();
            /** @var list<string> $itemIds */
            $itemIds = array_values($items->modelKeys());
            app(SearchIndexWriterService::class)->deleteByItemIds($itemIds);
            $itemQuery->delete();

            // The change log (#228) names erased items too: it goes with them.
            $this->inventory->forClient(ItemChange::query(), $company)->delete();
            $this->deleteGapReports($company, $itemIds);

            foreach ($lockedSources as $source) {
                $this->purgeSourceDependencies->execute($source);
            }
            $sources->delete();
            $this->deleteOrphanedNotifications($company->organisation_id);

            foreach ($lockedSources as $source) {
                app(BrainAssetStorageService::class)->erasePersonalData($source);
                app(LocalSourceSnapshotService::class)->forget($source->id);
            }

            // Logos (#257) are the client's data too.
            $logos = app(LogoStorageService::class);
            $logos->delete($company->organisation_id, $company->logo_path, 'companies');
            $company->forceFill(['logo_path' => null])->save();

            foreach (Product::query()->whereIn('id', $productIds)->whereNotNull('logo_path')->get() as $product) {
                $logos->delete($company->organisation_id, $product->logo_path, 'products');
                $product->forceFill(['logo_path' => null])->save();
            }

            $request->forceFill([
                'status' => OffboardingStatusEnum::Erased,
                'erased_at' => now(),
            ])->save();

            $this->activity->offboardingErased($company, $request, $causer, [
                'deleted_items' => $deletedItems,
                'revoked_keys' => $revokedKeys,
            ]);
        });

        return [
            'request' => $request->fresh() ?? $request,
            'deleted_items' => $deletedItems,
            'revoked_keys' => $revokedKeys,
        ];
    }

    /**
     * The client's reports, and those of the organisation that name one of its items: they keep its
     * title and path, and their text is about it. Results recorded for a report go with it.
     *
     * @param  list<string>  $itemIds
     */
    private function deleteGapReports(Company $company, array $itemIds): void
    {
        $this->inventory->forClient(GapReport::query(), $company)->delete();

        $isErased = array_fill_keys($itemIds, true);
        GapReport::query()->useWritePdo()->select(['id', 'related'])->where('organisation_id', $company->organisation_id)->whereNotNull('related')
            ->chunkById(self::GAP_REPORT_CHUNK, static function (Collection $reports) use ($isErased): void {
                GapReport::query()->whereKey($reports->filter(static fn (GapReport $report): bool => array_any(
                    $report->related ?? [], static fn (array $entry): bool => isset($isErased[$entry['item']]),
                ))->modelKeys())->delete();
            });
    }

    /** Notifications keep the name or title of their record, so they go when it is gone. */
    private function deleteOrphanedNotifications(string $organisationId): void
    {
        $tables = ['source_id' => 'sources', 'proposal_id' => 'proposals', 'gap_report_id' => 'gap_reports'];

        DB::table('notifications')->useWritePdo()->select(['id', 'data'])
            ->where('data', 'like', '%"organisation_id":"'.$organisationId.'"%')
            ->chunkById(self::NOTIFICATION_CHUNK, static function (SupportCollection $notifications) use ($tables): void {
                $payloads = $notifications->pluck('data', 'id')->map(static fn (string $data): array => (array) json_decode($data, true));
                $orphans = [];
                foreach ($tables as $key => $table) {
                    $referenced = $payloads->pluck($key)->filter()->unique()->values();
                    $gone = $referenced->diff(DB::table($table)->useWritePdo()->whereIn('id', $referenced)->pluck('id'))->flip();
                    $orphans = [...$orphans, ...$payloads->filter(static fn (array $data): bool => isset($data[$key]) && $gone->has($data[$key]))->keys()];
                }
                DB::table('notifications')->whereIn('id', $orphans)->delete();
            });
    }

    /**
     * @param  list<string>  $productIds
     */
    private function deleteContractCalls(string $companyId, array $productIds): void
    {
        ContractCall::query()
            ->where(function ($query) use ($companyId, $productIds): void {
                $query->where('company_id', $companyId);

                if ($productIds !== []) {
                    $query->orWhereIn('product_id', $productIds);
                }

                $query->orWhere(function ($scopeQuery) use ($companyId): void {
                    $scopeQuery->where('scope_type', ScopeTypeEnum::Company->value)
                        ->where('scope_id', $companyId);
                });

                if ($productIds !== []) {
                    $query->orWhere(function ($scopeQuery) use ($productIds): void {
                        $scopeQuery->where('scope_type', ScopeTypeEnum::Product->value)
                            ->whereIn('scope_id', $productIds);
                    });
                }
            })
            ->delete();
    }

    /**
     * Item totals follow their items. The organisation lock taken above keeps the rollup and lesson
     * deliveries out until this commits. Detached calls then count for the organisation alone. They
     * lose their client label, because their counted totals are gone and must not approve a label.
     *
     * @param  list<string>  $productIds
     */
    private function eraseUsage(string $organisationId, string $companyId, array $productIds): void
    {
        ContractCall::query()->whereIn('target_product_id', $productIds)->update([
            'target_product_id' => null,
            'client_type' => null,
            'response_token_estimate' => null,
            'response_omitted_count' => null,
            'response_has_session' => null,
            'response_repeated_items' => null,
            'response_release' => null,
            'response_visibility' => null,
        ]);
        DB::table('brain_call_days')->where('company_id', $companyId)->orWhereIn('product_id', $productIds)->delete();
        DB::table('brain_response_days')->where('company_id', $companyId)->orWhereIn('product_id', $productIds)->delete();
        // The next rollup decides again without the erased calls.
        DB::table('brain_client_type_groups')->where('organisation_id', $organisationId)->delete();
    }

    /**
     * @param  list<string>  $productIds
     */
    private function invalidateAgentSessions(string $companyId, array $productIds): void
    {
        AgentSession::query()
            ->whereNull('invalidated_at')
            ->where(function ($query) use ($companyId, $productIds): void {
                $query->where(function ($scopeQuery) use ($companyId): void {
                    $scopeQuery->where('scope_type', ScopeTypeEnum::Company->value)
                        ->where('scope_id', $companyId);
                });

                if ($productIds !== []) {
                    $query->orWhere(function ($scopeQuery) use ($productIds): void {
                        $scopeQuery->where('scope_type', ScopeTypeEnum::Product->value)
                            ->whereIn('scope_id', $productIds);
                    });
                }
            })
            ->update(['invalidated_at' => now()]);
    }

    /**
     * The mutex, then every principal and key the offboarding may revoke or deactivate: the owners
     * of the client-scoped keys and the organisation's agents, each with the agents they own.
     *
     * @param  list<string>  $productIds
     */
    private function lockCredentials(string $organisationId, string $companyId, array $productIds): void
    {
        $locks = app(CredentialLockService::class);
        // The mutex before enumerating: issuance takes it too, so no key issued meanwhile escapes.
        $locks->mutex();
        $scopedKeys = $this->scopedKeys($companyId, $productIds)->get(['id', 'owner_principal_id']);
        /** @var list<string> $roots */
        $roots = array_values(array_unique([
            ...$scopedKeys->pluck('owner_principal_id')->all(),
            ...Principal::query()->where('organisation_id', $organisationId)->where('type', PrincipalTypeEnum::Agent->value)->pluck('id')->all(),
        ]));
        $principalIds = $locks->withOwnedAgents($roots);
        /** @var list<string> $scopedKeyIds */
        $scopedKeyIds = $scopedKeys->pluck('id')->all();

        $locks->lock($principalIds, array_values(array_unique([...$scopedKeyIds, ...$locks->keysOf($principalIds)])));
    }

    /**
     * @param  list<string>  $productIds
     * @return Builder<ApiKey>
     */
    private function scopedKeys(string $companyId, array $productIds): Builder
    {
        return ApiKey::query()
            ->where(function ($query) use ($companyId, $productIds): void {
                $query->where(function ($scopeQuery) use ($companyId): void {
                    $scopeQuery->where('scope_type', ScopeTypeEnum::Company->value)
                        ->where('scope_id', $companyId);
                });

                if ($productIds !== []) {
                    $query->orWhere(function ($scopeQuery) use ($productIds): void {
                        $scopeQuery->where('scope_type', ScopeTypeEnum::Product->value)
                            ->whereIn('scope_id', $productIds);
                    });
                }
            });
    }

    /**
     * @param  list<string>  $productIds
     */
    private function revokeScopedKeys(string $companyId, array $productIds, ?User $actor): int
    {
        $keys = $this->scopedKeys($companyId, $productIds)->active()->get();

        foreach ($keys as $key) {
            $this->revokeApiKey->execute($key, $actor);
        }

        return $keys->count();
    }

    /**
     * Agent principals whose only remaining grants are for this client subtree.
     *
     * @param  list<string>  $productIds
     */
    private function deactivateScopedAgentPrincipals(
        string $organisationId,
        string $companyId,
        array $productIds,
        ?User $actor,
    ): void {
        $agents = Principal::query()
            ->active()
            ->where('organisation_id', $organisationId)
            ->where('type', PrincipalTypeEnum::Agent->value)
            ->get();

        foreach ($agents as $agent) {
            $grants = app(BrainGrantService::class)->availableFor($agent);
            $keys = $agent->apiKeys()->get();

            $isGrantScopedOnly = $grants->isNotEmpty() && $grants->every(
                fn (BrainGrantData $grant): bool => $this->isClientSubtreeScope(
                    $grant->scopeType,
                    $grant->scopeId,
                    $companyId,
                    $productIds,
                ),
            );

            $isKeyScopedOnly = $keys->every(
                fn (ApiKey $key): bool => $this->isClientSubtreeScope(
                    $key->scope_type,
                    $key->scope_id,
                    $companyId,
                    $productIds,
                ),
            );

            if ($isGrantScopedOnly && $isKeyScopedOnly) {
                $this->principals->deactivate($agent, $actor);
            }
        }
    }

    /**
     * @param  list<string>  $productIds
     */
    private function isClientSubtreeScope(
        ScopeTypeEnum $scopeType,
        string $scopeId,
        string $companyId,
        array $productIds,
    ): bool {
        if ($scopeType === ScopeTypeEnum::Company && $scopeId === $companyId) {
            return true;
        }

        return $scopeType === ScopeTypeEnum::Product
            && in_array($scopeId, $productIds, true);
    }
}
