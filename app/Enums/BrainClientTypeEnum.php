<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\ApiKey;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\MetaKey;

/**
 * The kind of client behind a brain call. Clients describe themselves, so this is a label and not
 * proof. Only the label is stored, because a raw client name can contain a person's name.
 */
enum BrainClientTypeEnum: string
{
    case Claude = 'claude';
    case ChatGpt = 'chatgpt';
    case Codex = 'codex';
    case Cursor = 'cursor';
    case Copilot = 'copilot';
    case Gemini = 'gemini';
    case Assistant = 'assistant';
    case Api = 'api';
    case Other = 'other';

    /** The first name wins that identifies a known client: OAuth client, MCP client, user agent. */
    public static function forCall(?ApiKey $apiKey, Request $request): self
    {
        // Only the in-app assistant reads the brain without a credential.
        if ($apiKey === null) {
            return self::Assistant;
        }

        // An OAuth grant's key carries its client's name, so this needs no extra query.
        return self::fromName($apiKey->oauth_client_id === null ? null : $apiKey->name)
            ?? self::fromName(self::mcpClientName($request))
            ?? self::fromName($request->userAgent())
            ?? ($request->is('api/*') ? self::Api : self::Other);
    }

    private static function fromName(?string $name): ?self
    {
        $name = strtolower($name ?? '');

        return match (true) {
            str_contains($name, 'copilot'), str_contains($name, 'visual studio code'), str_contains($name, 'vscode') => self::Copilot,
            str_contains($name, 'codex') => self::Codex,
            str_contains($name, 'cursor') => self::Cursor,
            str_contains($name, 'claude'), str_contains($name, 'anthropic') => self::Claude,
            str_contains($name, 'chatgpt'), str_contains($name, 'openai') => self::ChatGpt,
            str_contains($name, 'gemini') => self::Gemini,
            default => null,
        };
    }

    private static function mcpClientName(Request $request): ?string
    {
        // The metadata key contains dots, so it cannot be read with dot notation.
        $meta = $request->input('params._meta');
        $client = is_array($meta) ? ($meta[MetaKey::CLIENT_INFO->value] ?? null) : null;
        $name = is_array($client) ? ($client['name'] ?? null) : null;

        return is_string($name) ? $name : null;
    }
}
