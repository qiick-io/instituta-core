<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Exceptions\ContractException;
use App\Http\Controllers\Controller;
use App\Services\ActionCheckService;
use App\Services\IndexedContractService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "Check an action" on the Resolved page: the answer of instituta_check for the session perimeter.
 * A POST body keeps the description out of URLs and access logs. It records no gap.
 */
final class ResolvedActionCheckController extends Controller
{
    public function __invoke(
        Request $request,
        SessionPerimeterService $sessions,
        IndexedContractService $contract,
        ActionCheckService $checks,
    ): JsonResponse {
        // Not $request->validate(): a failed form request would redirect and flash the description into the session.
        $validator = Validator::make($request->only(['action_description', 'product']), [
            'action_description' => ['required', 'string', 'max:'.ActionCheckService::MAX_DESCRIPTION_LENGTH],
            'product' => ['nullable', 'string', 'uuid'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid value for '.implode(', ', array_keys($validator->failed())).'.'], 422);
        }

        /** @var array{action_description: string, product?: string|null} $validated */
        $validated = $validator->validated();
        $perimeter = $sessions->optionalPerimeter($request);
        abort_if($perimeter === null, 403);

        try {
            $productId = $contract->productIdForSelector($perimeter, $validated['product'] ?? null);
        } catch (ContractException) {
            // A hidden product gets the same answer as a missing one.
            abort(404);
        }

        return response()->json($checks->check($perimeter, null, $validated['action_description'], $productId));
    }
}
