<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Requests\Admin\BulkUserGroupActionRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates a bulk group action before identity confirmation, so a malformed ID list is a
 * validation error rather than a confirmation prompt.
 */
final readonly class ValidateUserGroupBulkActionMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        Validator::make($request->all(), BulkUserGroupActionRequest::inputRules())->validate();

        return $next($request);
    }
}
