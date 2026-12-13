<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OffboardingStatusEnum;
use App\Models\Organisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Backfills native sources at setup without resetting policy or recreating erased client stores. */
final readonly class ReconcileNativeSourcesAction
{
    public function __construct(private ProvisionNativeSourceAction $provisionSource) {}

    public function execute(): void
    {
        foreach (Organisation::query()->useWritePdo()->lazyById() as $candidate) {
            DB::transaction(function () use ($candidate): void {
                // Client erasure holds this lock until it records completion.
                $organisation = Organisation::query()->lockForUpdate()->find($candidate->id);
                if ($organisation === null) {
                    return;
                }

                $this->provisionSource->execute($organisation);
                $companies = $organisation->companies()->whereDoesntHave('offboardingRequests',
                    static fn (Builder $requests) => $requests->where('status', OffboardingStatusEnum::Erased));

                foreach ($companies->lazyById() as $company) {
                    $this->provisionSource->execute($company);
                    foreach ($company->products()->lazyById() as $product) {
                        $product->setRelation('company', $company);
                        $this->provisionSource->execute($product);
                    }
                }
            }, attempts: 3);
        }
    }
}
