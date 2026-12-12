<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ProposeBrainChangeAction;
use App\Actions\UpdateProposalStatusAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\IdempotencyKeyData;
use App\Data\ProposeBrainChangeData;
use App\Data\UpdateProposalStatusData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Http\Controllers\Api\V1\Concerns\ResolvesInstitutaApiContextTrait;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListProposalsRequest;
use App\Http\Requests\Api\ProposeBrainChangeRequest;
use App\Http\Requests\Api\UpdateProposalStatusRequest;
use App\Http\Resources\Api\ApiMessageResource;
use App\Http\Resources\Api\ProposalSummaryResource;
use App\Models\ApiKey;
use App\Models\Proposal;
use App\Services\IdempotencyKeyService;
use App\Services\ProposalQueryService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * REST write contract surface for brain proposals (#54).
 */
final class ProposalController extends Controller
{
    use ResolvesInstitutaApiContextTrait;

    public function __construct(
        private readonly ProposeBrainChangeAction $propose,
        private readonly UpdateProposalStatusAction $updateStatus,
        private readonly ProposalQueryService $queries,
        private readonly IdempotencyKeyService $idempotency,
    ) {}

    public function index(ListProposalsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $status = isset($validated['status'])
            ? ProposalStatusEnum::from($validated['status'])
            : null;

        return (new ProposalSummaryResource(
            $this->queries->list(
                $this->perimeter($request),
                $this->apiKey($request),
                $status,
                'api',
                $validated['cursor'] ?? null,
                isset($validated['limit']) ? (int) $validated['limit'] : 25,
            ),
        ))->response();
    }

    public function store(ProposeBrainChangeRequest $request): JsonResponse
    {
        $perimeter = $this->perimeter($request);
        $apiKey = $this->apiKey($request);

        return $this->idempotency->handle(
            $request,
            $apiKey,
            fn (string $key): ?Proposal => Proposal::query()->useWritePdo()->where('api_key_id', $apiKey->id)->where('idempotency_key', $key)->first(),
            fn (Proposal $proposal): JsonResponse => $this->replayed($perimeter, $proposal),
            fn (?IdempotencyKeyData $idempotency): JsonResponse => $this->open($request, $perimeter, $apiKey, $idempotency),
        );
    }

    private function open(ProposeBrainChangeRequest $request, PerimeterData $perimeter, ApiKey $apiKey, ?IdempotencyKeyData $idempotency): JsonResponse
    {
        try {
            $proposal = $this->propose->execute(
                $perimeter,
                $apiKey,
                ProposeBrainChangeData::fromInput($request->validated()),
                'api',
                idempotency: $idempotency,
            );
        } catch (InvalidArgumentException $exception) {
            return (new ApiMessageResource([
                'message' => $exception->getMessage(),
                'error' => ContractException::codeOf($exception)->value,
            ]))
                ->response()
                ->setStatusCode(422);
        }

        return (new ProposalSummaryResource($this->queries->toProposedSummary($perimeter, $proposal)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * A retry's answer, rebuilt from the proposal under the key's current perimeter (#379): what
     * the key can no longer propose or read is refused as a new request would be.
     */
    private function replayed(PerimeterData $perimeter, Proposal $proposal): JsonResponse
    {
        if ($perimeter->role === RoleEnum::Guest) {
            return (new ApiMessageResource(['message' => 'Guests cannot propose changes.', 'error' => ContractErrorCodeEnum::GuestRefused->value]))
                ->response()
                ->setStatusCode(422);
        }

        $current = $this->queries->findInPerimeter($perimeter, $proposal->id);

        if ($current === null) {
            return (new ApiMessageResource(['message' => 'Not found.', 'error' => ContractErrorCodeEnum::NotFound->value]))
                ->response()
                ->setStatusCode(404);
        }

        try {
            $this->propose->assertBackingItem($perimeter, $current);
        } catch (ContractException $exception) {
            return (new ApiMessageResource(['message' => $exception->getMessage(), 'error' => $exception->errorCode->value]))
                ->response()
                ->setStatusCode(422);
        }

        return (new ProposalSummaryResource($this->queries->toProposedSummary($perimeter, $current)))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateProposalStatusRequest $request, string $id): JsonResponse
    {
        $perimeter = $this->perimeter($request);
        $proposal = $this->queries->findInPerimeter($perimeter, $id);

        if ($proposal === null) {
            return (new ApiMessageResource(['message' => 'Not found.']))
                ->response()
                ->setStatusCode(404);
        }

        try {
            $updated = $this->updateStatus->execute(
                $perimeter,
                $this->apiKey($request),
                $proposal,
                new UpdateProposalStatusData(
                    status: ProposalStatusEnum::from($request->validated('status')),
                ),
                'api',
            );
        } catch (InvalidArgumentException $exception) {
            return (new ApiMessageResource([
                'message' => $exception->getMessage(),
                'error' => ContractException::codeOf($exception)->value,
            ]))
                ->response()
                ->setStatusCode(422);
        }

        return (new ProposalSummaryResource($this->queries->toSummary($updated)))->response();
    }
}
