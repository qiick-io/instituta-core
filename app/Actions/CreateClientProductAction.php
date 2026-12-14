<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ClientProductData;
use App\Enums\OffboardingStatusEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\LogoStorageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Creates a product under an owned client company.
 */
final class CreateClientProductAction
{
    public function __construct(
        private readonly ActivityEventLoggerService $activity,
        private readonly LogoStorageService $logos,
        private readonly ProvisionNativeSourceAction $nativeSource,
    ) {}

    public function execute(User $user, Company $company, ClientProductData $data): Product
    {
        Gate::forUser($user)->authorize('create', [Product::class, $company]);

        return DB::transaction(function () use ($company, $data, $user): Product {
            Organisation::query()->lockForUpdate()->findOrFail($company->organisation_id);
            abort_if($company->offboardingRequests()->where('status', OffboardingStatusEnum::Erased)->exists(), 403);

            $product = Product::query()->create([
                'company_id' => $company->id,
                'name' => $data->name,
                'slug' => $data->slug,
                'inherits_from_parent' => $data->inheritsFromParent,
                'logo_path' => $this->logos->update($company->organisation_id, null, $data->logo, false, 'products'),
            ]);
            $product->setRelation('company', $company);
            $this->nativeSource->execute($product, $user);
            $this->activity->productCreated($product, $company, $user);

            return $product;
        });
    }
}
