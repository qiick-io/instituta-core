<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\McpErrorData;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\VaultVersion;
use App\Services\IndexedContractService;
use App\Services\Mcp\McpCredentialGuidanceService;
use App\Services\VaultSnapshotService;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use RuntimeException;

/**
 * Request-scoped access to the authenticated API key perimeter for HTTP MCP tools.
 */
final class HttpBrainContext
{
    public const int EMBEDDING_TIMEOUT_SECONDS = 5;

    public const string ALL_PRODUCTS_DESCRIPTION = 'Use the organisation or client perimeter at the same snapshot without inheriting the session product. Exclusive with product_id.';

    public function __construct(
        private readonly IndexedContractService $contract = new IndexedContractService,
    ) {}

    public function contract(): IndexedContractService
    {
        return $this->contract;
    }

    public function perimeter(): PerimeterData
    {
        $perimeter = request()->attributes->get('instituta.perimeter');
        if (! $perimeter instanceof PerimeterData) {
            throw new RuntimeException('HTTP MCP perimeter is not set. Authenticate with a Bearer API key.');
        }

        return $perimeter;
    }

    public function apiKey(): ApiKey
    {
        $key = request()->attributes->get('instituta.api_key');
        if (! $key instanceof ApiKey) {
            throw new RuntimeException('HTTP MCP API key is not set. Authenticate with a Bearer API key.');
        }

        return $key;
    }

    /** @return array<string, mixed> */
    public function identity(string $operation = 'instituta_scopes'): array
    {
        $perimeter = $this->perimeter();
        $key = $this->apiKey();

        return [
            ...$this->contract->scopes($perimeter, $key, $operation),
            'limits' => app(McpCredentialGuidanceService::class)->limits($perimeter, $key),
        ];
    }

    /** @param array<string, mixed> $content */
    public function resourceJson(array $content): Response
    {
        return Response::text(json_encode($content, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Validates a resource page URI before passing its cursor and filters to the perimeter-scoped read.
     *
     * @param  array<string, list<string>>  $filterRules
     * @param  Closure(?string, int, array<string, mixed>): array<string, mixed>  $read
     */
    public function readPage(Request $request, array $filterRules, Closure $read): Response
    {
        $cursor = $request->get('cursor');

        if ($cursor !== 'first' && (! is_string($cursor) || ! Str::isUuid($cursor))) {
            return Response::error(ContractErrorCodeEnum::ValidationFailed->mcpText('cursor must be first or a valid UUID.'));
        }

        $uri = $request->uri();
        $query = $uri === null ? null : parse_url($uri, PHP_URL_QUERY);
        parse_str(is_string($query) ? $query : '', $parameters);
        $validator = Validator::make($parameters, [
            ...$filterRules,
            'limit' => ['integer', 'between:1,100'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages([
                'uri' => ContractErrorCodeEnum::ValidationFailed->mcpText($validator->errors()->first()),
            ]);
        }

        $filters = $validator->validated();

        return $this->resourceJson($read($cursor === 'first' ? null : $cursor, (int) ($filters['limit'] ?? 25), $filters));
    }

    /** @return array<string, mixed> */
    public function freezeOutputSchema(JsonSchema $schema): array
    {
        return [
            'frozen' => $schema->boolean(),
            'vault_version_id' => $schema->string(),
            'label' => $schema->string(),
        ];
    }

    /** @return array<string, mixed> */
    public static function lessonConflictsOutputSchema(JsonSchema $schema): array
    {
        return [
            'lesson_conflicts' => $schema->array()->items($schema->object([
                'lesson_id' => $schema->string()->required(),
                'citation' => $schema->object()->required(),
                'rule' => $schema->object([
                    'item' => $schema->string()->required(),
                    'citation' => $schema->object()->required(),
                ])->required(),
                'next_step' => $schema->string()->required(),
            ]))->description('Matching lessons withheld because they contradict a governing rule or decision. Follow the rule.'),
        ];
    }

    /** @return array<string, mixed> */
    public function snapshotSchema(JsonSchema $schema): array
    {
        return [
            'session' => $schema->string()->description('Session handle returned by instituta_context or instituta_check')->nullable(),
            'as_of' => $schema->string()->description('Vault label or ISO 8601 timestamp. Exclusive with session.')->nullable(),
        ];
    }

    /** Resolve the product after selecting the snapshot so the opt-out only affects product selection. */
    public function sessionProductSelector(Request $request): ?string
    {
        $productId = $request->get('product_id');
        $allProducts = $request->get('all_products', false);
        if ($productId !== null && ! is_string($productId)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'product_id must be a string.');
        }
        if (! is_bool($allProducts)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'all_products must be a boolean.');
        }
        if (! $allProducts) {
            return $productId ?? VaultSnapshotService::contextDefaults()?->productId;
        }
        if ($productId !== null) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Use all_products without product_id.');
        }
        if ($this->perimeter()->scopeType === ScopeTypeEnum::Product) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'all_products requires an organisation or client credential.');
        }

        return null;
    }

    /** @param Closure(?VaultVersion): array<string, mixed> $read */
    public function readSnapshot(Request $request, Closure $read, bool $shouldLoadContextDefaults = false): ResponseFactory
    {
        $session = $request->get('session');
        try {
            $snapshot = app(VaultSnapshotService::class)->select($this->perimeter(), $this->apiKey(), $session, $request->get('as_of'), $shouldLoadContextDefaults);
        } catch (ContractException $exception) {
            $code = $session !== null && $exception->errorCode === ContractErrorCodeEnum::NotFound
                ? ContractErrorCodeEnum::SessionUnavailable : $exception->errorCode;

            return (new McpErrorData($code))->response($exception->getMessage());
        }

        try {
            return Response::structured($read($snapshot));
        } catch (ContractException $exception) {
            return (new McpErrorData($exception->errorCode))->response($exception->getMessage());
        }
    }
}
