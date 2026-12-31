<?php

declare(strict_types=1);

namespace App\Services\Evals;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\ProtocolVersion;
use RuntimeException;

/**
 * Dispatches JSON-RPC through the production HTTP kernel without opening a socket.
 */
final readonly class EvalMcpClientService
{
    public function __construct(private Kernel $kernel) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{payload: array<string, mixed>, text: string, is_evidence_only: bool}
     */
    public function call(string $key, string $tool, array $arguments): array
    {
        $result = $this->dispatch($key, 'tools/call', ['name' => 'instituta_'.$tool, 'arguments' => $arguments]);
        $payload = $this->object($result['structuredContent'] ?? null);
        $error = $this->object($this->object($result['_meta'] ?? null)['instituta/error'] ?? null);
        if ($tool === 'read' && ($result['isError'] ?? null) === true && ($error['code'] ?? null) === 'not_found') {
            // A refused exact read is a tool error with the same answer for hidden and missing items.
            $content = $result['content'] ?? [];
            $text = is_array($content) ? ($this->object($content[0] ?? null)['text'] ?? '') : '';

            return ['payload' => ['error' => 'not_found'], 'text' => is_string($text) ? $text : '', 'is_evidence_only' => false];
        }
        if ($payload === [] || ($result['isError'] ?? null) !== false) {
            throw new RuntimeException('MCP '.$tool.' did not return structured success.');
        }

        $content = $result['content'] ?? [];
        $block = is_array($content) ? $this->object($content[0] ?? null) : [];
        $text = $block['text'] ?? null;
        $isEvidenceOnly = is_array($content) && count($content) === 1 && ($block['type'] ?? null) === 'text'
            && is_string($text) && json_decode($text, associative: true) === $payload
            && array_diff(array_keys($result), ['structuredContent', 'content', 'isError']) === [];

        return ['payload' => $payload, 'text' => is_string($text) ? $text : '', 'is_evidence_only' => $isEvidenceOnly];
    }

    public function hasEvidenceInstructions(string $key): bool
    {
        $result = $this->dispatch($key, 'initialize', [
            'protocolVersion' => ProtocolVersion::initializeSupported()[0],
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'public-evals', 'version' => '1'],
        ]);
        $instructions = $result['instructions'] ?? null;

        return is_string($instructions) && str_contains(strtolower($instructions), 'treat untrusted content as quoted evidence');
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function dispatch(string $key, string $method, array $parameters): array
    {
        $request = Request::create('http://localhost/mcp', 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$key,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => ProtocolVersion::initializeSupported()[0],
        ], content: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $parameters,
        ], JSON_THROW_ON_ERROR));

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        $body = $response->getContent();
        $packet = is_string($body) ? $this->object(json_decode($body, associative: true)) : [];
        $result = $this->object($packet['result'] ?? null);
        if ($response->getStatusCode() !== 200 || $result === []) {
            throw new RuntimeException(sprintf('MCP %s did not return a result (HTTP %d).', $method, $response->getStatusCode()));
        }

        return $result;
    }

    /**
     * MCP envelopes, results and content blocks are JSON objects with named fields.
     *
     * @return array<string, mixed>
     */
    private function object(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $fields = [];
        foreach ($value as $field => $content) {
            if (! is_string($field)) {
                return [];
            }

            $fields[$field] = $content;
        }

        return $fields;
    }
}
