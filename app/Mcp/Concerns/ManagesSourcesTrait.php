<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Brain\Exceptions\DenylistHitException;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\Mcp\McpSecretArgumentGuardService;
use App\Services\Mcp\McpSourceManagementService;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * The shared gate of the source tools: discovery and calls need the tool's sources scope, unknown
 * arguments are refused before validation, errors never echo a value, and every call leaves one
 * bounded audit entry with its outcome, whether it succeeded, was refused or failed.
 */
trait ManagesSourcesTrait
{
    /** Set by a handler once the source is authorised, for the call audit. */
    private ?string $auditedSourceId = null;

    /** @var array<string, scalar|list<string>> Bounded outcome details for the call audit; never arguments. */
    private array $auditDetails = [];

    abstract protected function requiredScope(): ApiKeyScopeEnum;

    /** @return array<string, mixed> Laravel validation rules for the tool's arguments. */
    abstract protected function argumentRules(): array;

    /** Hide the tool from discovery for keys without its scope; calls still get the contract error. */
    public function shouldRegister(HttpBrainContext $brain): bool
    {
        return ! in_array(request()->input('method'), ['tools/list', 'server/discover'], true)
            || $brain->apiKey()->hasScope($this->requiredScope());
    }

    /**
     * @param  Closure(McpSourceActorData, array<string, mixed>): array<string, mixed>  $handle
     */
    protected function runSourceTool(Request $request, Closure $handle): Response|ResponseFactory
    {
        $brain = app(HttpBrainContext::class);
        $sources = app(McpSourceManagementService::class);
        $arguments = $request->all();
        $actor = null;
        $outcome = 'error';
        $this->auditedSourceId = null;
        $this->auditDetails = [];

        try {
            $refusal = app(McpSecretArgumentGuardService::class)->refusal($arguments, array_keys($this->argumentRules()));

            if ($refusal !== null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, $refusal);
            }

            $actor = $sources->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());
            $validator = Validator::make($arguments, $this->argumentRules());

            if ($validator->fails()) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.implode(', ', array_keys($validator->failed())).'.');
            }

            if ($this->requiredScope() === ApiKeyScopeEnum::SourcesWrite) {
                $sources->hitWriteLimit($actor);
            }

            $result = $handle($actor, $validator->validated());
            $outcome = 'ok';

            return Response::structured($result);
        } catch (ContractException $exception) {
            $outcome = $exception->errorCode->value;

            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        } catch (ValidationException|DenylistHitException|InvalidArgumentException) {
            // Internal messages can quote stored values or denylist tokens.
            $outcome = ContractErrorCodeEnum::ValidationFailed->value;

            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('The source changed or the change is not allowed. Review it in Instituta (links.source).'));
        } finally {
            $this->auditCall($brain, $actor, $outcome);
        }
    }

    private function auditCall(HttpBrainContext $brain, ?McpSourceActorData $actor, string $outcome): void
    {
        $key = $brain->apiKey();
        // A refusal before the actor resolves (lost role, missing scope) still names the key's creator.
        $creator = $actor !== null ? $actor->person : ($key->created_by === null ? null : User::withTrashed()->find($key->created_by));

        app(ActivityEventLoggerService::class)->log('sources', 'source.mcp_call', 'source.mcp_call', null, $creator, [
            'organisation_id' => $key->organisation_id,
            'api_key_id' => $key->id,
            'creator_id' => $key->created_by,
            'source_id' => $this->auditedSourceId,
            'tool' => $this->name(),
            'outcome' => $outcome,
            'channel' => 'mcp',
            ...$this->auditDetails,
        ]);
    }
}
