<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Data\IdempotencyKeyData;
use App\Data\McpErrorData;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Exceptions\ContractRateLimitedException;
use App\Exceptions\GapDraftAudienceException;
use App\Mcp\Support\HttpBrainContext;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpReviewAccessService;
use Closure;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * The shared gate of the review and admin tools (#753, #784, #789): discovery and calls need the tool's scope and a
 * creator who owns the scope now, unknown arguments are refused, errors never echo a value, and
 * every call leaves one audit entry that names records and never text.
 */
trait RunsReviewToolTrait
{
    use ValidatesToolArgumentsTrait;

    private bool $hasAudited = false;

    abstract protected function requiredScope(): ApiKeyScopeEnum;

    /** @return array<string, mixed> Laravel validation rules for the tool's arguments. */
    abstract protected function argumentRules(): array;

    /** @throws ContractException When the credential or its creator has no access now. */
    protected function actor(HttpBrainContext $brain): McpReviewActorData
    {
        return app(McpReviewAccessService::class)->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());
    }

    /** Hide the tool from discovery without current access. A direct call still gets the contract error. */
    public function shouldRegister(HttpBrainContext $brain): bool
    {
        if (! in_array(request()->input('method'), ['tools/list', 'server/discover'], true)) {
            return true;
        }

        try {
            $this->actor($brain);

            return true;
        } catch (ContractException) {
            return false;
        }
    }

    /**
     * @param  Closure(McpReviewActorData, array<string, mixed>): array<string, mixed>  $handle
     */
    protected function runReviewTool(Request $request, Closure $handle): Response|ResponseFactory
    {
        $brain = app(HttpBrainContext::class);
        $outcome = 'error';
        $this->hasAudited = false;

        try {
            $actor = $this->actor($brain);
            $response = Response::structured($handle($actor, $this->validatedArguments($request->all())));
            $outcome = 'ok';

            return $response;
        } catch (ContractRateLimitedException $exception) {
            $outcome = $exception->errorCode->value;

            // Review and admin tools refuse inside a 200 JSON-RPC result, unlike feedback and propose.
            return (new McpErrorData($exception->errorCode, retryAfterSeconds: $exception->retryAfter))->response($exception->refusal);
        } catch (ContractException $exception) {
            $outcome = $exception->errorCode->value;

            $error = Response::error($exception->errorCode->mcpText($exception->getMessage()));
            if ($exception instanceof GapDraftAudienceException) {
                return (new ResponseFactory($error))->withStructuredContent([
                    'error' => $exception->errorCode->value,
                    'suggested_audience' => $exception->suggestedAudience,
                ]);
            }

            return $error;
        } finally {
            if ($outcome !== 'ok') {
                // Preserve the original refusal or failure if recording it also fails.
                rescue(fn () => $this->auditCall($brain, $outcome));
            } elseif (! $this->hasAudited) {
                $this->auditCall($brain, $outcome);
            }
        }
    }

    /** The activity event of this tool's calls. */
    protected function auditEvent(): string
    {
        return 'gap.mcp_call';
    }

    /**
     * @param  list<string>  $gapIds
     * @param  array{proposal_ids?: list<string>, decision_set_id?: string|null}  $reviewed
     */
    protected function auditCall(HttpBrainContext $brain, string $outcome, array $gapIds = [], ?string $proposalId = null, array $reviewed = []): void
    {
        $key = $brain->apiKey();
        $perimeter = $brain->perimeter();

        app(ActivityEventLoggerService::class)->logDurably('brain', $this->auditEvent(), $this->auditEvent(),
            $key->created_by === null ? null : User::withTrashed()->find($key->created_by), [
                'organisation_id' => $key->organisation_id,
                'scope_type' => $perimeter->scopeType->value,
                'scope_id' => $perimeter->scopeId,
                'api_key_id' => $key->id,
                'creator_id' => $key->created_by,
                'principal_id' => $perimeter->principalId,
                'oauth_client_id' => $key->oauth_client_id,
                'tool' => $this->name(),
                'outcome' => $outcome,
                'gap_ids' => $gapIds,
                'proposal_id' => $proposalId,
                ...$reviewed,
                'channel' => 'mcp',
            ]);
        $this->hasAudited = true;
    }

    /**
     * The retry key of a write, bound to its exact arguments.
     *
     * @param  array<string, mixed>  $arguments
     * @param  string|null  $serverKey  A key the server made. It wins over the header, which can differ on a repeated call.
     */
    protected function idempotency(#[\SensitiveParameter] array $arguments, ?string $serverKey = null): ?IdempotencyKeyData
    {
        $header = $serverKey ?? trim((string) request()->header(IdempotencyKeyService::HEADER));
        if ($header === '') {
            return null;
        }

        $key = app(IdempotencyKeyService::class)->canonicalKey($header)
            ?? throw new ContractException(ContractErrorCodeEnum::IdempotencyKeyInvalid, 'The Idempotency-Key must be a UUID.');

        return new IdempotencyKeyData($key, hash_hmac('sha256', json_encode($arguments, JSON_THROW_ON_ERROR), config()->string('app.key')));
    }
}
