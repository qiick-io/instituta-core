<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ApplyMcpSourcePolicyAction;
use App\Actions\UpdateSourceAction;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\McpSourceActorData;
use App\Data\SourceFormData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Mcp\Concerns\ManagesSourcesTrait;
use App\Models\Source;
use App\Services\Mcp\McpSourceManagementService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Changes a source's schedule, default visibility and policy. Free text (name, branch, folder,
 * repository, connection) is never accepted: a person changes it in the web UI.
 */
#[Name('instituta_source_update')]
#[Description('Change a source\'s default_visibility (at most the key\'s and its creator\'s limit) or sync_interval_minutes, and ask for a trust or personal data change. Send only the fields to change. Needs sources:write; the key and the person who created it must be owners with access to the whole scope (no area or folder limits) who may manage the source. It never takes free text or secrets: the name, branch, folder, repository and connection are changed by a person in Instituta (links.source). A lower trust_level applies at once when the creator has the trust permission; a higher trust_level or any allows_personal_data change is only recorded as a pending request that a person confirms in Instituta (links.source).')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaSourceUpdateTool extends Tool
{
    use ManagesSourcesTrait;

    private const array SETTINGS = ['default_visibility', 'sync_interval_minutes'];

    public function __construct(private readonly McpSourceManagementService $sources) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'source_id' => $schema->string()->description('Source UUID from instituta_sources')->required(),
            'default_visibility' => $schema->string()->enum(array_column(VisibilityEnum::cases(), 'value'))->nullable(),
            'sync_interval_minutes' => $schema->integer()->description('Scheduled sync interval in minutes, 0 to turn it off')->nullable(),
            'trust_level' => $schema->string()->enum(array_column(TrustLevelEnum::cases(), 'value'))->description('Lower: applied. Higher: recorded as a request for a person to confirm')->nullable(),
            'allows_personal_data' => $schema->boolean()->description('Recorded as a request for a person to confirm')->nullable(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, fn (McpSourceActorData $actor, array $arguments): array => DB::transaction(function () use ($actor, $arguments): array {
            // Authorised under the row lock, so the checked source is the one that changes.
            $source = $this->sources->manageableSource($actor, $arguments['source_id']);
            $this->auditedSourceId = $source->id;

            if ($source->provider === SourceProviderEnum::Local) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Local sources are managed in Instituta only.');
            }

            $changes = Arr::only(array_filter($arguments, static fn (mixed $value): bool => $value !== null), self::SETTINGS);

            if (isset($changes['default_visibility']) && ! $this->sources->mayGrantVisibility($actor, VisibilityEnum::from($changes['default_visibility']))) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'default_visibility is above what this key or its creator may see.');
            }

            if ($changes !== []) {
                $form = $this->form($source, $changes);
                $this->sources->asPerson($actor, static fn () => app(UpdateSourceAction::class)->execute($source, $form, $actor->person));
                $this->auditDetails['changed'] = array_keys($changes);
            }

            $pending = app(ApplyMcpSourcePolicyAction::class)->execute(
                $actor,
                $source,
                isset($arguments['trust_level']) ? TrustLevelEnum::from($arguments['trust_level']) : null,
                isset($arguments['allows_personal_data']) ? (bool) $arguments['allows_personal_data'] : null,
            );
            $this->auditDetails['pending'] = $pending;
            $status = $this->sources->sources($actor, $source->id)[0]
                ?? throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The change would take the source out of this key\'s perimeter.');

            return [
                'source' => $status,
                'pending_confirmation' => $pending,
                'links' => $this->sources->links($source->id),
            ];
        }));
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::SourcesWrite;
    }

    protected function argumentRules(): array
    {
        return [
            'source_id' => ['required', 'uuid'],
            'default_visibility' => ['nullable', Rule::enum(VisibilityEnum::class)],
            'sync_interval_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'trust_level' => ['nullable', Rule::enum(TrustLevelEnum::class)],
            'allows_personal_data' => ['nullable', 'boolean'],
        ];
    }

    /** @param  array<string, mixed>  $changes */
    private function form(Source $source, array $changes): SourceFormData
    {
        return SourceFormData::fromValidated([
            'name' => $source->name,
            'provider' => $source->provider->value,
            'remote_url' => $source->remote_url,
            'local_path' => $source->local_path,
            'ref' => $source->ref,
            'path' => $source->path,
            'adapter' => $source->adapter->value,
            'default_visibility' => $source->default_visibility->value,
            'is_shared' => $source->is_shared,
            'sync_interval_minutes' => $source->sync_interval_minutes ?? 0,
            'git_credential_id' => $source->git_credential_id,
            ...$changes,
        ]);
    }
}
