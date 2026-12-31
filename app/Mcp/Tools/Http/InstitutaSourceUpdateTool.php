<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ApplyMcpSourcePolicyAction;
use App\Actions\ManageNativeSourcePolicyAction;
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
 * Changes a source's schedule and handles policy requests. A person manages source ownership,
 * visibility, sharing and repository settings in the web UI.
 */
#[Name('instituta_source_update')]
#[Description('Change a repository sync schedule or request source policy changes. Needs sources:write and unrestricted owner access for the key and its creator. Native trust, default_visibility and is_shared changes are requests for a person to review in Instituta. Whenever pending_confirmation is non-empty, send the person links.review if present, otherwise links.source, to finish it. Repository visibility and sharing are managed in the web app. Registry source trust demotions can apply immediately when permitted.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaSourceUpdateTool extends Tool
{
    use ManagesSourcesTrait;

    private const array SETTINGS = ['sync_interval_minutes'];

    public function __construct(private readonly McpSourceManagementService $sources) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'source_id' => $schema->string()->description('Source UUID from instituta_sources')->required(),
            'sync_interval_minutes' => $schema->integer()->description('Scheduled sync interval in minutes, 0 to turn it off')->nullable(),
            'trust_level' => $schema->string()->enum(array_column(TrustLevelEnum::cases(), 'value'))->description('Lower: applied. Higher: recorded as a request for a person to confirm')->nullable(),
            'allows_personal_data' => $schema->boolean()->description('Recorded as a request for a person to confirm')->nullable(),
            'default_visibility' => $schema->string()->enum(array_column(VisibilityEnum::cases(), 'value'))->description('A native source visibility request.')->nullable(),
            'is_shared' => $schema->boolean()->description('A company-level native source sharing request.')->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'source' => $this->sourceStatusOutputSchema($schema)->required(),
            'pending_confirmation' => $schema->array()->items($schema->string()->enum($this->sourcePolicyRequestKinds()))->required(),
            'links' => $schema->object([
                'add_source' => $schema->string()->required(),
                'connections' => $schema->string()->required(),
                'source' => $schema->string()->required(),
                'review' => $schema->string(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, function (McpSourceActorData $actor, array $arguments): array {
            // Authorised under the row lock, so the checked source is the one that changes.
            $source = $this->sources->manageableSource($actor, $arguments['source_id'], allowsNativePolicy: true);
            $this->auditedSourceId = $source->id;

            if ($source->provider === SourceProviderEnum::Local) {
                throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Local sources are managed in Instituta only.');
            }

            if ($source->provider === SourceProviderEnum::Native) {
                if (isset($arguments['sync_interval_minutes']) || isset($arguments['allows_personal_data'])) {
                    throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'Native sources accept only trust, visibility and sharing requests.');
                }

                $pending = app(ManageNativeSourcePolicyAction::class)->request($actor, $source, $arguments);
                $this->auditDetails['pending'] = $pending;

                return [
                    'source' => $this->sources->sources($actor, $source->id)[0],
                    'pending_confirmation' => $pending,
                    'links' => ['review' => route('review.proposals.index'), ...$this->sources->links($source->id)],
                ];
            }

            if (isset($arguments['default_visibility']) || isset($arguments['is_shared'])) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Manage repository visibility and sharing in Instituta.');
            }

            $changes = Arr::only(array_filter($arguments, static fn (mixed $value): bool => $value !== null), self::SETTINGS);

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
        }, shouldCommitWithAudit: true);
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::SourcesWrite;
    }

    protected function argumentRules(): array
    {
        return [
            'source_id' => ['required', 'uuid'],
            'sync_interval_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'trust_level' => ['nullable', Rule::enum(TrustLevelEnum::class)],
            'allows_personal_data' => ['nullable', 'boolean'],
            'default_visibility' => ['nullable', Rule::enum(VisibilityEnum::class)],
            'is_shared' => ['nullable', 'boolean'],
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
            'sync_interval_minutes' => $source->sync_interval_minutes ?? 0,
            'git_credential_id' => $source->connection_id,
            ...$changes,
        ]);
    }
}
