<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ApplyMcpSourcePolicyAction;
use App\Actions\RegisterSourceAction;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\McpSourceActorData;
use App\Data\SourceFormData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceAdapterEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Mcp\Concerns\ManagesSourcesTrait;
use App\Models\GitCredential;
use App\Models\Source;
use App\Services\Mcp\McpSourceManagementService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
 * Registers a Git or GitHub repository with an existing connection and queues its first sync.
 */
#[Name('instituta_source_add')]
#[Description('Add a Git or GitHub repository as a source in the key\'s scope and queue its first sync. Needs sources:write, and the key and the person who created it must be owners. Use an existing connection: pass connection_id from instituta_sources for a private repository. This tool never accepts tokens, passwords or private keys and refuses arguments that contain one; if no connection fits, give a person links.add_source or links.connections to finish in Instituta. The source starts untrusted without personal data: trust_level above untrusted and allows_personal_data true are recorded as requests that a person with the permission confirms in Instituta (links.source); they are never applied by this tool.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(true)]
class InstitutaSourceAddTool extends Tool
{
    use ManagesSourcesTrait;

    public function __construct(private readonly McpSourceManagementService $sources) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Display name')->required(),
            'remote_url' => $schema->string()->description('HTTPS URL of the repository, without credentials')->required(),
            'provider' => $schema->string()->enum(['github', 'git'])->description('github (default for github.com) or git')->nullable(),
            'connection_id' => $schema->string()->description('UUID of an existing connection for the same host, from instituta_sources')->nullable(),
            'ref' => $schema->string()->description('Branch or tag; default main')->nullable(),
            'path' => $schema->string()->description('Folder inside the repository to read; default the whole repository')->nullable(),
            'adapter' => $schema->string()->enum(array_column(SourceAdapterEnum::cases(), 'value'))->description('Content format; default instituta')->nullable(),
            'default_visibility' => $schema->string()->enum(array_column(VisibilityEnum::cases(), 'value'))->description('Visibility of entries without their own; at most the key\'s and its creator\'s limit; default internal')->nullable(),
            'sync_interval_minutes' => $schema->integer()->description('Scheduled sync interval, 0 to turn it off; default the provider\'s')->nullable(),
            'trust_level' => $schema->string()->enum(array_column(TrustLevelEnum::cases(), 'value'))->description('Above untrusted: recorded as a request for a person to confirm')->nullable(),
            'allows_personal_data' => $schema->boolean()->description('true: recorded as a request for a person to confirm')->nullable(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runSourceTool($request, fn (McpSourceActorData $actor, array $arguments): array => DB::transaction(function () use ($actor, $arguments): array {
            $form = $this->form($actor, $arguments);
            $source = $this->sources->asPerson($actor, function () use ($actor, $form): Source {
                if (! Gate::forUser($actor->person)->allows('create', [Source::class, $actor->personPerimeter])) {
                    throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key cannot add sources here.');
                }

                return app(RegisterSourceAction::class)->execute($actor->keyPerimeter, $form);
            });
            $this->sources->log($actor, 'source.added_via_mcp', $source, ['connection_id' => $form->gitCredentialId]);
            $pending = app(ApplyMcpSourcePolicyAction::class)->execute(
                $actor,
                $source,
                isset($arguments['trust_level']) ? TrustLevelEnum::from($arguments['trust_level']) : null,
                isset($arguments['allows_personal_data']) ? (bool) $arguments['allows_personal_data'] : null,
            );

            return [
                'source' => $this->sources->sources($actor, $source->id)[0] ?? ['id' => $source->id],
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
            'name' => ['required', 'string', 'max:255'],
            'remote_url' => ['required', 'string', 'max:2048', 'starts_with:https://'],
            'provider' => ['nullable', Rule::in([SourceProviderEnum::Github->value, SourceProviderEnum::Git->value])],
            'connection_id' => ['nullable', 'uuid'],
            'ref' => ['nullable', 'string', 'max:255'],
            'path' => ['nullable', 'string', 'max:512'],
            'adapter' => ['nullable', Rule::enum(SourceAdapterEnum::class)],
            'default_visibility' => ['nullable', Rule::enum(VisibilityEnum::class)],
            'sync_interval_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'trust_level' => ['nullable', Rule::enum(TrustLevelEnum::class)],
            'allows_personal_data' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @throws ContractException
     */
    private function form(McpSourceActorData $actor, array $arguments): SourceFormData
    {
        $remoteUrl = trim((string) $arguments['remote_url']);
        $host = strtolower((string) parse_url($remoteUrl, PHP_URL_HOST));
        $visibility = VisibilityEnum::from($arguments['default_visibility'] ?? VisibilityEnum::Internal->value);
        $connectionId = $arguments['connection_id'] ?? null;

        if (! $this->sources->mayGrantVisibility($actor, $visibility)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'default_visibility is above what this key or its creator may see.');
        }

        if ($connectionId !== null) {
            $connection = GitCredential::query()->active()->whereKey($connectionId)->first();

            if ($connection === null || $connection->organisation_id !== $actor->key->organisation_id || $connection->host !== $host) {
                throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'connection_id must be an unexpired connection of this organisation for the repository host. A person adds new connections in Instituta: '.$this->sources->links()['connections']);
            }
        }

        return SourceFormData::fromValidated([
            'name' => $arguments['name'],
            'provider' => $arguments['provider'] ?? ($host === 'github.com' ? SourceProviderEnum::Github->value : SourceProviderEnum::Git->value),
            'remote_url' => $remoteUrl,
            'ref' => $arguments['ref'] ?? 'main',
            'path' => $arguments['path'] ?? null,
            'adapter' => $arguments['adapter'] ?? SourceAdapterEnum::Instituta->value,
            'default_visibility' => $visibility->value,
            'is_shared' => false,
            'sync_interval_minutes' => $arguments['sync_interval_minutes'] ?? null,
            'git_credential_id' => $connectionId,
        ]);
    }
}
