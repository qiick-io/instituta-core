<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Brain\Data\PerimeterData;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\VaultVersion;
use App\Services\IndexedContractService;
use App\Services\VaultSnapshotService;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use RuntimeException;

/**
 * Request-scoped access to the authenticated API key perimeter for HTTP MCP tools.
 */
final class HttpBrainContext
{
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

    /** @param array<string, mixed> $content */
    public function resourceJson(array $content): Response
    {
        return Response::text(json_encode($content, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
    public function snapshotSchema(JsonSchema $schema): array
    {
        return [
            'session' => $schema->string()->description('Session handle returned by instituta_context')->nullable(),
            'as_of' => $schema->string()->description('Vault label or ISO 8601 timestamp. Exclusive with session.')->nullable(),
        ];
    }

    /** @param Closure(?VaultVersion): array<string, mixed> $read */
    public function readSnapshot(Request $request, Closure $read): Response|ResponseFactory
    {
        try {
            $snapshot = app(VaultSnapshotService::class)->select($this->perimeter(), $this->apiKey(), $request->get('session'), $request->get('as_of'));

            return Response::structured($read($snapshot));
        } catch (ContractException $exception) {
            return Response::error($exception->errorCode->mcpText($exception->getMessage()));
        }
    }
}
