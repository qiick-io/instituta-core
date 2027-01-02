<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Http\Controllers\Api\V1\Concerns\ResolvesInstitutaApiContextTrait;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ItemTableRequest;
use App\Http\Resources\Api\ApiMessageResource;
use App\Http\Resources\Api\BrainContractResource;
use App\Services\IndexedContractService;
use Illuminate\Http\JsonResponse;

/**
 * REST structured table rows for an indexed item, optionally filtered.
 */
final class ItemTableController extends Controller
{
    use ResolvesInstitutaApiContextTrait;

    public function __construct(private readonly IndexedContractService $contract) {}

    public function __invoke(ItemTableRequest $request, string $id, string $key): JsonResponse
    {
        $validated = $request->validated();

        $filter = $this->parseFilter($validated['filter'] ?? null);

        try {
            $table = $this->contract->table(
                $this->perimeter($request),
                $this->apiKey($request),
                $this->itemReference($request, $id),
                $key,
                $filter,
                $this->snapshot($request),
                $validated['cursor'] ?? null,
            );
        } catch (ContractException $exception) {
            if ($exception->errorCode !== ContractErrorCodeEnum::ValidationFailed) {
                throw $exception;
            }

            return (new ApiMessageResource(['message' => $exception->getMessage(), 'error' => $exception->errorCode->value]))
                ->response()
                ->setStatusCode(422);
        }

        if ($table === null) {
            return (new ApiMessageResource(['message' => 'Not found.']))
                ->response()
                ->setStatusCode(404);
        }

        $response = (new BrainContractResource($table))->response();
        if (is_string($table['next_cursor'] ?? null)) {
            $response->header('Link', '<'.$request->fullUrlWithQuery(['cursor' => $table['next_cursor']]).'>; rel="next"');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseFilter(mixed $filter): ?array
    {
        if ($filter === null || $filter === '') {
            return null;
        }

        if (is_array($filter)) {
            /** @var array<string, mixed> $filter */
            return $filter;
        }

        if (! is_string($filter)) {
            return null;
        }

        $decoded = json_decode($filter, true);

        return is_array($decoded) ? $decoded : null;
    }
}
