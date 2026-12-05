<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Brain\Data\PerimeterData;
use App\Models\ApiKey;
use App\Services\BrainWriteGateService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses REST write routes unless the key holds brain:write and is not a guest.
 */
final class RequireBrainWriteMiddleware
{
    public function __construct(
        private readonly BrainWriteGateService $writeGate = new BrainWriteGateService,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->attributes->get('instituta.api_key');
        $perimeter = $request->attributes->get('instituta.perimeter');

        if (! $key instanceof ApiKey || ! $perimeter instanceof PerimeterData) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $refusal = $this->writeGate->refusal($key, $perimeter, 'api');
        if ($refusal !== null) {
            return response()->json(['message' => $refusal->getMessage(), 'error' => $refusal->errorCode->value], 403);
        }

        return $next($request);
    }
}
