<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Actions\ManageNativeSourcePolicyAction;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Exceptions\DenylistHitException;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Exceptions\ContractException;
use App\Mcp\Support\HttpBrainContext;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpReadResponseService;
use App\Services\Mcp\McpSecretArgumentGuardService;
use App\Services\Mcp\McpSourceManagementService;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Support\Facades\DB;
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

    private bool $hasAuditedSuccess = false;

    abstract protected function requiredScope(): ApiKeyScopeEnum;

    /** @return array<string, mixed> Laravel validation rules for the tool's arguments. */
    abstract protected function argumentRules(): array;

    /** @return list<string> */
    protected function sourcePolicyRequestKinds(): array
    {
        return [...array_keys(ManageNativeSourcePolicyAction::FIELDS), SourcePolicyRequest::KIND_PERSONAL_DATA];
    }

    /** The same allowlisted status object is returned by source listing and updates. */
    protected function sourceStatusOutputSchema(JsonSchema $schema): ObjectType
    {
        $nullableTrust = [...array_column(TrustLevelEnum::cases(), 'value'), null];

        return $schema->object([
            'id' => $schema->string()->required(),
            'provider' => $schema->string()->enum(SourceProviderEnum::class)->required(),
            'host' => $schema->string()->nullable()->required(),
            'adapter' => $schema->string()->enum(SourceAdapterEnum::class)->required(),
            'default_visibility' => $schema->string()->enum(VisibilityEnum::class)->required(),
            'sync_interval_minutes' => $schema->integer()->nullable()->required(),
            'connection_id' => $schema->string()->nullable()->required(),
            'sync_status' => $schema->string()->enum(SyncStatusEnum::class)->required(),
            'last_synced_at' => $schema->string()->nullable()->required(),
            'last_sync' => $schema->object([
                'reason' => $schema->string()->nullable()->required(),
                'items_upserted' => $schema->integer()->nullable()->required(),
                'sections_upserted' => $schema->integer()->nullable()->required(),
                'issue_count' => $schema->integer()->nullable()->required(),
                'skipped_count' => $schema->integer()->nullable()->required(),
            ])->withoutAdditionalProperties()->nullable()->required(),
            'maximum_trust_level' => $schema->string()->enum(TrustLevelEnum::class)->required(),
            'declared_trust_level' => $schema->string()->enum($nullableTrust)->nullable()->required(),
            'trust_level' => $schema->string()->enum(TrustLevelEnum::class)->required(),
            'allows_personal_data' => $schema->boolean()->required(),
            'pending_requests' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'kind' => $schema->string()->enum($this->sourcePolicyRequestKinds())->required(),
                'trust_level' => $schema->string()->enum($nullableTrust)->nullable()->required(),
                'allows_personal_data' => $schema->boolean()->nullable()->required(),
                'requested_at' => $schema->string()->nullable()->required(),
            ])->withoutAdditionalProperties())->required(),
            'manage_url' => $schema->string()->required(),
        ])->withoutAdditionalProperties();
    }

    /** Hide the tool from discovery for keys without its scope; calls still get the contract error. */
    public function shouldRegister(HttpBrainContext $brain): bool
    {
        return ! in_array(request()->input('method'), ['tools/list', 'server/discover'], true)
            || $brain->apiKey()->hasScope($this->requiredScope());
    }

    /**
     * @param  Closure(McpSourceActorData, array<string, mixed>): array<string, mixed>  $handle
     */
    protected function runSourceTool(Request $request, Closure $handle, bool $shouldCommitWithAudit = false): Response|ResponseFactory
    {
        $brain = app(HttpBrainContext::class);
        $sources = app(McpSourceManagementService::class);
        $arguments = $request->all();
        $actor = null;
        $outcome = 'error';
        $this->auditedSourceId = null;
        $this->auditDetails = [];
        $this->hasAuditedSuccess = false;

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

            $validated = $validator->validated();
            $respond = function () use ($handle, $actor, $validated, $brain, $shouldCommitWithAudit): ResponseFactory {
                $payload = $handle($actor, $validated);
                if ($this->requiredScope() === ApiKeyScopeEnum::SourcesRead) {
                    $estimate = IndexedContractService::responseTokens($payload);
                    $payload[McpReadResponseService::ESTIMATE] = $estimate;
                    $this->auditDetails[McpReadResponseService::ESTIMATE] = $estimate;
                }
                $response = Response::structured($payload);

                // A source update and its audit must commit together.
                if ($shouldCommitWithAudit) {
                    $this->auditCall($brain, $actor, 'ok');
                }

                return $response;
            };
            $response = $shouldCommitWithAudit ? DB::transaction($respond) : $respond();
            $outcome = 'ok';

            return $response;
        } catch (ContractException $exception) {
            $outcome = $exception->errorCode->value;

            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        } catch (ValidationException|DenylistHitException|InvalidArgumentException) {
            // Internal messages can quote stored values or denylist tokens.
            $outcome = ContractErrorCodeEnum::ValidationFailed->value;

            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('The source changed or the change is not allowed. Review it in Instituta (links.source).'));
        } finally {
            if ($outcome !== 'ok') {
                // Preserve the original refusal or failure if recording it also fails.
                rescue(fn () => $this->auditCall($brain, $actor, $outcome));
            } elseif (! $this->hasAuditedSuccess) {
                $this->auditCall($brain, $actor, $outcome);
            }
        }
    }

    /** @param array<string, scalar|list<string>> $details */
    private function auditCall(HttpBrainContext $brain, ?McpSourceActorData $actor, string $outcome, array $details = []): void
    {
        $key = $brain->apiKey();
        // A refusal before the actor resolves (lost role, missing scope) still names the key's creator.
        $creator = $actor !== null ? $actor->person : ($key->created_by === null ? null : User::withTrashed()->find($key->created_by));

        app(ActivityEventLoggerService::class)->logDurably('sources', 'source.mcp_call', 'source.mcp_call', $creator, [
            'organisation_id' => $key->organisation_id,
            'api_key_id' => $key->id,
            'creator_id' => $key->created_by,
            'source_id' => $this->auditedSourceId,
            'tool' => $this->name(),
            'outcome' => $outcome,
            'channel' => 'mcp',
            ...$this->auditDetails,
            ...$details,
        ]);
        $this->hasAuditedSuccess = $outcome === 'ok';
    }
}
