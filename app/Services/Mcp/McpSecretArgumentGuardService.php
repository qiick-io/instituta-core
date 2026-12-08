<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/**
 * MCP source tools never take credentials: connections and secrets are entered by a person in the
 * web UI. This refuses arguments that look like one, so a token pasted by an agent is never stored,
 * logged or sent to a Git host.
 */
final class McpSecretArgumentGuardService
{
    /** Argument names that only ever carry a secret. */
    private const string SECRET_NAME_PATTERN = '/token|password|passphrase|secret|private[_-]?key|ssh[_-]?key|credential|api[_-]?key|authori[sz]ation|cookie/i';

    /** Known token and key formats, and URLs carrying credentials in their user part. */
    private const array SECRET_VALUE_PATTERNS = [
        '/-----BEGIN [A-Z ]*(PRIVATE KEY|CERTIFICATE)/',
        '/\b(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|glpat-[A-Za-z0-9_-]{20,}|xox[abpr]-[A-Za-z0-9-]{10,})/',
        '/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{16,}/i',
        '#[a-z][a-z0-9+.-]*://(?!git@)[^/\s@]+@#i',
    ];

    /** A long run mixing upper case, lower case and digits reads as a generated token, not a name or a commit. */
    private const string OPAQUE_TOKEN_PATTERN = '/[A-Za-z0-9]{32,}/';

    /**
     * Why the arguments are refused, or null when they carry nothing secret.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  list<string>  $allowedNames
     */
    public function refusal(array $arguments, array $allowedNames): ?string
    {
        foreach (array_keys($arguments) as $name) {
            if (! in_array($name, $allowedNames, true)) {
                return preg_match(self::SECRET_NAME_PATTERN, (string) $name) === 1
                    ? 'This tool never accepts tokens, passwords or private keys. Ask a person to add the connection in Instituta (links.connections) and pass its connection_id.'
                    : 'Unknown argument '.mb_substr((string) $name, 0, 64).'.';
            }
        }

        foreach ($arguments as $value) {
            if (is_string($value) && $this->looksSecret($value)) {
                return 'An argument looks like a token, password or private key. This tool never accepts secrets: a person adds the connection in Instituta (links.connections) and you pass its connection_id.';
            }
        }

        return null;
    }

    private function looksSecret(string $value): bool
    {
        foreach (self::SECRET_VALUE_PATTERNS as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        if (preg_match_all(self::OPAQUE_TOKEN_PATTERN, $value, $matches) > 0) {
            foreach ($matches[0] as $run) {
                if (preg_match('/[A-Z]/', $run) === 1 && preg_match('/[a-z]/', $run) === 1 && preg_match('/\d/', $run) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
