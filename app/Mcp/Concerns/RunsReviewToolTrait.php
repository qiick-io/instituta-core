<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\Mcp\McpReviewAccessService;
use Closure;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * The shared gate of the review tools (#753): discovery and calls need the tool's scope and a
 * creator who owns the scope now, unknown arguments are refused, errors never echo a value, and
 * every call leaves one audit entry that names records and never text.
 */
trait RunsReviewToolTrait
{
    private bool $hasAudited = false;

    abstract protected function requiredScope(): ApiKeyScopeEnum;

    /** @return array<string, mixed> Laravel validation rules for the tool's arguments. */
    abstract protected function argumentRules(): array;

    /** Hide the tool from discovery without current access. A direct call still gets the contract error. */
    public function shouldRegister(HttpBrainContext $brain): bool
    {
        if (! in_array(request()->input('method'), ['tools/list', 'server/discover'], true)) {
            return true;
        }

        try {
            app(McpReviewAccessService::class)->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());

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
            $actor = app(McpReviewAccessService::class)->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());
            $arguments = $request->all();
            $rules = $this->argumentRules();

            if (array_diff_key($arguments, $rules) !== []) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'An argument is not accepted by this tool.');
            }

            $validator = Validator::make($arguments, $rules);
            if ($validator->fails()) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.implode(', ', array_keys($validator->failed())).'.');
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            $response = Response::structured($handle($actor, $validated));
            $outcome = 'ok';

            return $response;
        } catch (ContractException $exception) {
            $outcome = $exception->errorCode->value;

            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        } finally {
            if ($outcome !== 'ok') {
                // Preserve the original refusal or failure if recording it also fails.
                rescue(fn () => $this->auditCall($brain, $outcome));
            } elseif (! $this->hasAudited) {
                $this->auditCall($brain, $outcome);
            }
        }
    }

    /** @param list<string> $gapIds */
    protected function auditCall(HttpBrainContext $brain, string $outcome, array $gapIds = [], ?string $proposalId = null): void
    {
        $key = $brain->apiKey();
        $perimeter = $brain->perimeter();

        app(ActivityEventLoggerService::class)->logDurably('brain', 'gap.mcp_call', 'gap.mcp_call',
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
                'channel' => 'mcp',
            ]);
        $this->hasAudited = $outcome === 'ok';
    }
}
