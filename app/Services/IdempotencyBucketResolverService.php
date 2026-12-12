<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Models\ApiKey;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;

/**
 * Idempotency-Key records belong to the API key that authenticated the request.
 *
 * The bucket comes only from the key {@see AuthenticateApiKeyMiddleware}
 * bound on the request, never from request input, so two keys (and two people) never share a
 * record even when they send the same Idempotency-Key and body. A request without an
 * authenticated key has no bucket, and the middleware answers 503 instead of guessing one.
 */
final class IdempotencyBucketResolverService implements CredentialBucketResolverContract
{
    public function bucket(Request $request): ?string
    {
        $key = $request->attributes->get('instituta.api_key');

        return $key instanceof ApiKey ? 'api-key:'.$key->id : null;
    }
}
