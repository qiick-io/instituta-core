<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainClientsService;
use App\Services\LogoStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves private raster logos within the same perimeter as the client and product listings. */
final class ClientLogoController extends Controller
{
    public function __construct(private readonly BrainClientsService $clients, private readonly LogoStorageService $logos) {}

    public function company(Request $request, Company $company): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('view', $company);
        abort_unless($this->clients->visibleClients($user, $company->organisation_id)->whereKey($company->id)->exists(), 404);

        return $this->logos->stream($company->organisation_id, $company->logo_path, 'companies');
    }

    public function product(Request $request, Company $company, Product $product, BrainPerimeterQueryService $perimeters): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('viewAny', [Product::class, $company]);
        $perimeter = $this->clients->ownerPerimeter($user, $company->organisation_id);
        abort_if($perimeter === null, 404);
        abort_unless($perimeters->restrict(Product::query(), $perimeter)->where('company_id', $company->id)->whereKey($product->id)->exists(), 404);

        return $this->logos->stream($company->organisation_id, $product->logo_path, 'products');
    }
}
