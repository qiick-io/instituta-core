<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Brain\Exceptions\DenylistHitException;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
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
 * The shared gate of the source tools: discovery and calls need the tool's sources scope, arguments
 * that look like secrets are refused before validation, and every refusal keeps its contract code.
 */
trait ManagesSourcesTrait
{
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
        $secretRefusal = app(McpSecretArgumentGuardService::class)->refusal($arguments, array_keys($this->argumentRules()));

        try {
            if ($secretRefusal !== null) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, $secretRefusal);
            }

            $actor = $sources->actor($brain->apiKey(), $brain->perimeter(), $this->requiredScope());
            $validator = Validator::make($arguments, $this->argumentRules());

            if ($validator->fails()) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, $validator->errors()->first());
            }

            if ($this->requiredScope() === ApiKeyScopeEnum::SourcesWrite) {
                $sources->hitWriteLimit($actor);
            }

            return Response::structured($handle($actor, $validator->validated()));
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        } catch (ValidationException $exception) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText($exception->validator->errors()->first()));
        } catch (DenylistHitException|InvalidArgumentException $exception) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText($exception->getMessage()));
        }
    }
}
