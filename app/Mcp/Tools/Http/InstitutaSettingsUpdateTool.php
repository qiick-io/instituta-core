<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Http;

use App\Actions\ApplyMcpSettingsChangeAction;
use App\Data\McpReviewActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Mcp\Concerns\RunsAdminToolTrait;
use App\Mcp\Support\HttpBrainContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

/** Changes the settings an agent may change for an owner (#796). */
#[Name('instituta_settings_update')]
#[Description('Change MCP-listed settings from instituta_admin view settings (admin:write). Send product_id, client_id or organisation_id to pick scope. Send 1–10 changes with expected_value. Lesson value null reverts to inherited; apply_below needs override_count first. Retention shortens on the web only. Other settings return page_url. Optional HTTP Idempotency-Key UUID for retries.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InstitutaSettingsUpdateTool extends Tool
{
    use RunsAdminToolTrait;

    private const int CALLS_PER_MINUTE = 10;

    private const int MAX_CHANGES = 10;

    private const array VALUE_TYPES = ['string', 'integer', 'boolean', 'null'];

    public function __construct(private readonly ApplyMcpSettingsChangeAction $apply) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'changes' => $schema->array()->items($schema->object([
                'key' => $schema->string()->enum(ApplyMcpSettingsChangeAction::keys())->required(),
                'value' => $schema->union(self::VALUE_TYPES)->description('The new value, in the type that instituta_admin returned.')->required(),
                'expected_value' => $schema->union(self::VALUE_TYPES)->description('The current value as you read it.')->required(),
                'product_id' => $schema->string()->format('uuid')->description('Lesson settings only: this product.'),
                'client_id' => $schema->string()->format('uuid')->description('Lesson settings only: the default for the products of this client or own company.'),
                'organisation_id' => $schema->string()->format('uuid')->description('Lesson settings only: the default for the whole organisation.'),
                'apply_below' => $schema->boolean()->description('With client_id or organisation_id: remove the own value of every client and product below, so that they follow this one.'),
            ])->withoutAdditionalProperties())->min(1)->max(self::MAX_CHANGES)->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'settings' => $schema->array()->items($schema->object([
                'key' => $schema->string()->required(),
                'product_id' => $schema->string()->nullable()->required(),
                'client_id' => $schema->string()->nullable()->required(),
                'organisation_id' => $schema->string()->nullable()->required(),
                'previous_value' => $schema->union(self::VALUE_TYPES)->required(),
                'was_inherited' => $schema->boolean()->description('True when previous_value came from the scope above. Send null to restore that.')->required(),
                'value' => $schema->union(self::VALUE_TYPES)->required(),
                'is_inherited' => $schema->boolean()->required(),
                'removed_overrides' => $schema->array()->items($schema->object([
                    'client_id' => $schema->string()->nullable()->required(),
                    'product_id' => $schema->string()->nullable()->required(),
                    'previous_value' => $schema->union(self::VALUE_TYPES)->required(),
                ])->withoutAdditionalProperties())->description('The own values that apply_below removed.')->required(),
            ])->withoutAdditionalProperties())->required(),
        ];
    }

    public function handle(Request $request, HttpBrainContext $brain): Response|ResponseFactory
    {
        $this->auditedDetails = ['setting_keys' => [], 'product_ids' => [], 'client_ids' => [], 'organisation_ids' => []];

        return $this->runReviewTool($request, function (McpReviewActorData $actor, array $arguments) use ($brain): array {
            /** @var array{changes: non-empty-list<array{key: string, value: mixed, expected_value: mixed, product_id?: string|null, client_id?: string|null, organisation_id?: string|null, apply_below?: bool|int|string|null}>} $arguments Validated by argumentRules(). */
            $this->auditedDetails = [
                // A key outside the list could hold any text.
                'setting_keys' => array_values(array_intersect(ApplyMcpSettingsChangeAction::keys(), array_column($arguments['changes'], 'key'))),
                'product_ids' => array_values(array_unique(array_filter(array_column($arguments['changes'], 'product_id')))),
                'client_ids' => array_values(array_unique(array_filter(array_column($arguments['changes'], 'client_id')))),
                'organisation_ids' => array_values(array_unique(array_filter(array_column($arguments['changes'], 'organisation_id')))),
            ];
            $this->hitAdminLimit($actor, 'settings', self::CALLS_PER_MINUTE, 'Too many settings changes.');

            return $this->apply->execute($actor, $arguments['changes'], $this->idempotency($arguments), fn () => $this->auditCall($brain, 'ok'));
        });
    }

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::AdminWrite;
    }

    /** @return array<string, mixed> */
    protected function argumentRules(): array
    {
        return [
            'changes' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_CHANGES],
            'changes.*' => ['required', 'array:key,value,expected_value,product_id,client_id,organisation_id,apply_below'],
            'changes.*.key' => ['required', 'string', 'max:255'],
            // The type and range of each setting are checked with its key.
            'changes.*.value' => ['present'],
            'changes.*.expected_value' => ['present'],
            'changes.*.product_id' => ['nullable', 'string', 'uuid'],
            'changes.*.client_id' => ['nullable', 'string', 'uuid'],
            'changes.*.organisation_id' => ['nullable', 'string', 'uuid'],
            'changes.*.apply_below' => ['nullable', 'boolean'],
        ];
    }
}
