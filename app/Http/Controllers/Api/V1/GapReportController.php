<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ReportGapAction;
use App\Brain\Data\PerimeterData;
use App\Data\IdempotencyKeyData;
use App\Exceptions\ContractException;
use App\Exceptions\ContractRateLimitedException;
use App\Http\Controllers\Api\V1\Concerns\ResolvesInstitutaApiContextTrait;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ReportGapRequest;
use App\Http\Resources\Api\ApiMessageResource;
use App\Http\Resources\Api\BrainContractResource;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Services\IdempotencyKeyService;
use Illuminate\Http\JsonResponse;

/**
 * REST gap reports (#229): any key that can read may report a gap; nothing in the brain changes.
 */
final class GapReportController extends Controller
{
    use ResolvesInstitutaApiContextTrait;

    public function __construct(
        private readonly ReportGapAction $report,
        private readonly IdempotencyKeyService $idempotency,
    ) {}

    public function __invoke(ReportGapRequest $request): JsonResponse
    {
        $perimeter = $this->perimeter($request);
        $apiKey = $this->apiKey($request);

        return $this->idempotency->handle(
            $request,
            $apiKey,
            fn (string $key): ?GapReport => GapReport::query()->useWritePdo()->where('api_key_id', $apiKey->id)->where('idempotency_key', $key)->first(),
            fn (GapReport $gapReport): JsonResponse => $this->replayed($perimeter, $gapReport),
            fn (?IdempotencyKeyData $idempotency): JsonResponse => $this->file($request, $perimeter, $apiKey, $idempotency),
        );
    }

    private function file(ReportGapRequest $request, PerimeterData $perimeter, ApiKey $apiKey, ?IdempotencyKeyData $idempotency): JsonResponse
    {
        try {
            $gapReport = $this->report->execute($perimeter, $apiKey, $request->toData(), 'api', $idempotency);
        } catch (ContractException $exception) {
            return $this->refused($exception);
        }

        return $this->created($gapReport, $gapReport->related ?? []);
    }

    /**
     * A retry's answer, rebuilt under the key's current perimeter (#379): a related item the key
     * can no longer read refuses the replay exactly as it would refuse a new report.
     */
    private function replayed(PerimeterData $perimeter, GapReport $gapReport): JsonResponse
    {
        try {
            return $this->created($gapReport, $this->report->currentRelated($perimeter, $gapReport));
        } catch (ContractException $exception) {
            return $this->refused($exception);
        }
    }

    /**
     * @param  array<int, mixed>  $related
     */
    private function created(GapReport $gapReport, array $related): JsonResponse
    {
        return (new BrainContractResource([
            'id' => $gapReport->id,
            'kind' => $gapReport->kind->value,
            'status' => $gapReport->status->value,
            'summary' => $gapReport->summary,
            'related' => $related,
        ]))->response()->setStatusCode(201);
    }

    private function refused(ContractException $exception): JsonResponse
    {
        $response = (new ApiMessageResource(['message' => $exception->getMessage(), 'error' => $exception->errorCode->value]))->response();
        if ($exception instanceof ContractRateLimitedException) {
            return $response->setStatusCode(429)->withHeaders([
                'Retry-After' => (string) $exception->retryAfter,
                'X-RateLimit-Limit' => (string) $exception->limit,
                'X-RateLimit-Remaining' => '0',
                'X-RateLimit-Reset' => (string) (now()->getTimestamp() + $exception->retryAfter),
            ]);
        }

        return $response->setStatusCode(422);
    }
}
