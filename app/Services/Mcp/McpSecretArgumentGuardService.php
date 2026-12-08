<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/**
 * MCP source tools never take credentials or free text. Every argument is a server-issued
 * identifier, an enum, a number or a boolean, so a secret has nowhere to go; names, branches,
 * folders, repositories and connections are entered by a person in the web UI. This refuses any
 * other argument without echoing its name or value.
 */
final class McpSecretArgumentGuardService
{
    /** Argument names that only ever carry a secret. */
    private const string SECRET_NAME_PATTERN = '/token|password|passphrase|secret|private[_-]?key|ssh[_-]?key|credential|api[_-]?key|authori[sz]ation|cookie/i';

    /**
     * Why the arguments are refused, or null when every name is one the tool declares.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  list<string>  $allowedNames
     */
    public function refusal(array $arguments, array $allowedNames): ?string
    {
        $unknown = array_diff(array_map(strval(...), array_keys($arguments)), $allowedNames);

        if ($unknown === []) {
            return null;
        }

        foreach ($unknown as $name) {
            if (preg_match(self::SECRET_NAME_PATTERN, $name) === 1) {
                return 'This tool never accepts tokens, passwords or private keys. A person adds connections and secrets in Instituta (links.connections).';
            }
        }

        return 'An argument is not accepted by this tool. Names, branches, folders and repositories are changed by a person in Instituta (links.source or links.add_source).';
    }
}
