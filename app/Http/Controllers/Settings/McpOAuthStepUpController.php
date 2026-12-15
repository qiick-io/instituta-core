<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Requests\Settings\McpOAuthStepUpRequest;
use App\Services\Mcp\McpOAuthStepUpService;
use Illuminate\Http\JsonResponse;

/** Provides the JSON transport for the shared confirmation dialog. */
final class McpOAuthStepUpController
{
    public function begin(McpOAuthStepUpRequest $request, McpOAuthStepUpService $stepUp): JsonResponse
    {
        return response()->json($stepUp->begin($request), headers: ['Cache-Control' => 'no-store']);
    }

    public function verify(McpOAuthStepUpRequest $request, McpOAuthStepUpService $stepUp): JsonResponse
    {
        return response()->json($stepUp->verify($request), headers: ['Cache-Control' => 'no-store']);
    }
}
