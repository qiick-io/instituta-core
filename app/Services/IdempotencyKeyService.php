<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\IdempotencyKeyData;
use App\Enums\ContractErrorCodeEnum;
use App\Models\ApiKey;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Idempotency-Key for the retryable REST creates (#379, draft-ietf-httpapi-idempotency-key-header).
 *
 * The key and the request fingerprint are written on the row the create inserts, in the same
 * transaction, under a unique (api_key_id, idempotency_key) index. So a retry finds the row even
 * when the first request failed after its commit, and two racing requests cannot both insert.
 * No response is stored: a replay rebuilds it from the row under the caller's current perimeter,
 * so it never shows what the key can no longer read. The cache lock only turns a retry that
 * overlaps the first request into a 409; correctness rests on the unique index.
 */
final class IdempotencyKeyService
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAY_HEADER = 'Idempotent-Replayed';

    /** Longer than any create handler; also the Retry-After of a 409. */
    public const int LOCK_SECONDS = 60;

    /**
     * @template TModel of Model
     *
     * @param  Closure(string): (TModel|null)  $find  The row this API key created with the key, if any.
     * @param  Closure(TModel): JsonResponse  $replay  The response for that row, checked under the current perimeter.
     * @param  Closure(IdempotencyKeyData|null): JsonResponse  $create  The create itself, storing the key on its row.
     */
    public function handle(Request $request, ?ApiKey $apiKey, Closure $find, Closure $replay, Closure $create): JsonResponse
    {
        $header = trim((string) $request->headers->get(self::HEADER, ''));

        if ($header === '' || $apiKey === null) {
            return $create(null);
        }

        $key = $this->canonicalKey($header);

        if ($key === null) {
            return $this->refuse(ContractErrorCodeEnum::IdempotencyKeyInvalid, 'The Idempotency-Key must be a UUID.', 400);
        }

        if (! $request->isJson()) {
            return $this->refuse(ContractErrorCodeEnum::IdempotencyUnsupportedMedia, 'A request with an Idempotency-Key must send JSON.', 415);
        }

        $idempotency = new IdempotencyKeyData($key, $this->fingerprint($request));
        $lock = Cache::lock('idempotency:'.$apiKey->id.':'.$key, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->refuse(ContractErrorCodeEnum::IdempotencyInProgress, 'A request with this Idempotency-Key is still running.', 409)
                ->header('Retry-After', (string) self::LOCK_SECONDS);
        }

        try {
            $existing = $find($key);

            if ($existing !== null) {
                return $this->replay($existing, $idempotency, $replay);
            }

            try {
                return $create($idempotency);
            } catch (UniqueConstraintViolationException $exception) {
                // Another request inserted the row after the lock expired: answer as its retry.
                $existing = $find($key) ?? throw $exception;

                return $this->replay($existing, $idempotency, $replay);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The binding to write with a create, inside its transaction. Locking the key row orders the
     * write against a revocation, deactivation or erasure (which update that row): a key revoked
     * first gets no binding, and a revocation that comes after clears the committed one.
     */
    public function bindable(?ApiKey $apiKey, ?IdempotencyKeyData $idempotency): ?IdempotencyKeyData
    {
        if ($apiKey === null || $idempotency === null) {
            return null;
        }

        $isActive = ApiKey::query()->useWritePdo()->whereKey($apiKey->id)->whereNull('revoked_at')->lockForUpdate()->exists();

        return $isActive ? $idempotency : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $existing
     * @param  Closure(TModel): JsonResponse  $replay
     */
    private function replay(Model $existing, IdempotencyKeyData $idempotency, Closure $replay): JsonResponse
    {
        if (! hash_equals((string) $existing->getAttribute('idempotency_fingerprint'), $idempotency->fingerprint)) {
            return $this->refuse(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This Idempotency-Key was used for a different request.', 422);
        }

        $response = $replay($existing);

        return $response->isSuccessful() ? $response->header(self::REPLAY_HEADER, 'true') : $response;
    }

    /** A UUID, bare or as an RFC 9651 String (the draft's syntax). */
    private function canonicalKey(string $header): ?string
    {
        if (preg_match('/\A"([^"\\\\]*)"\z/', $header, $matches) === 1) {
            $header = $matches[1];
        }

        return Str::isUuid($header) ? strtolower($header) : null;
    }

    /**
     * Every input the handler reads: the method, the target path, the raw query string as received
     * (Laravel fills fields the JSON body omits from it; Symfony's normalised form sorts and keeps
     * spellings PHP merges, so it could hide a change) and the exact body bytes, so no JSON re-encoding can merge
     * distinct values (a big integer and a string of the same digits, {} and []). A client retries
     * by resending the same request.
     */
    private function fingerprint(Request $request): string
    {
        return hash('sha256', implode("\n", [
            $request->getMethod(),
            $request->getPathInfo(),
            $request->server->getString('QUERY_STRING'),
            $request->getContent(),
        ]));
    }

    private function refuse(ContractErrorCodeEnum $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message, 'error' => $code->value], $status);
    }
}
