<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * Connects a trusted local project to Instituta without writing credentials or brain content.
 */
final class InstitutaAgentKitCommand extends Command
{
    protected $signature = 'instituta:agent-kit {path : Existing project directory}
        {--client=codex : codex or claude}
        {--url= : HTTPS MCP endpoint, defaults to APP_URL/mcp}
        {--product= : Product UUID to include in the context pointer}';

    protected $description = 'Write project MCP configuration and a short Instituta instruction pointer';

    private const string MARKDOWN_START = '<!-- instituta:begin -->';

    private const string MARKDOWN_END = '<!-- instituta:end -->';

    private const string TOML_START = '# instituta:begin';

    private const string TOML_END = '# instituta:end';

    public function handle(): int
    {
        $project = realpath((string) $this->argument('path'));
        $client = $this->option('client');
        $url = $this->option('url') ?? rtrim((string) config('app.url'), '/').'/mcp';
        $product = $this->option('product');

        if ($project === false || ! is_dir($project) || ! in_array($client, ['codex', 'claude'], true)) {
            $this->error('Provide an existing project directory and select codex or claude.');

            return self::FAILURE;
        }

        if (! $this->isEndpoint($url) || ($product !== null && ! Str::isUuid($product))) {
            $this->error('Provide an HTTPS MCP endpoint and, optionally, a product UUID.');

            return self::FAILURE;
        }

        $configuration = $project.($client === 'codex' ? '/.codex/config.toml' : '/.mcp.json');
        $instructions = $project.($client === 'codex' ? '/AGENTS.md' : '/CLAUDE.md');

        try {
            $configurationContents = $this->existingFile($configuration);
            $instructionContents = $this->existingFile($instructions);
            $newConfiguration = $client === 'codex'
                ? $this->codexConfig($configurationContents, $url)
                : $this->claudeConfig($configurationContents, $url);

            $productHint = $product === null ? '' : ' Set `product_id` to `'.$product.'`.';
            $pointer = '## Instituta

Before starting a task, call `instituta_context` with the task.'.$productHint
                .' Follow applicable authoritative rules and cite their source. Browse available playbooks through MCP Skills.';

            $newInstructions = $this->replaceBlock($instructionContents, self::MARKDOWN_START, self::MARKDOWN_END, $pointer);

            File::ensureDirectoryExists(dirname($configuration));
            $this->writeFile($configuration, $newConfiguration, 0600);
            $this->writeFile($instructions, $newInstructions, 0644);
        } catch (InvalidArgumentException|JsonException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Wrote project MCP configuration and the Instituta pointer.');

        return self::SUCCESS;
    }

    private function isEndpoint(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']);
    }

    private function existingFile(string $filename): string
    {
        $directory = dirname($filename);

        if (is_link($filename) || is_link($directory) || (file_exists($directory) && ! is_dir($directory))
            || (file_exists($filename) && ! is_file($filename))) {
            throw new InvalidArgumentException('Use regular project files and directories for the agent kit.');
        }

        return is_file($filename) ? File::get($filename) : '';
    }

    /** Atomically writes a project file with permissions no broader than its existing mode or the given ceiling. */
    private function writeFile(string $filename, string $contents, int $maximumMode): void
    {
        $existingMode = is_file($filename) ? @fileperms($filename) : $maximumMode;
        $temporaryFile = @tempnam(dirname($filename), '.instituta-');

        try {
            // Write while the temporary file is private, then apply even a read-only mode before publishing it.
            if ($existingMode === false || $temporaryFile === false || dirname($temporaryFile) !== dirname($filename)
                || @file_put_contents($temporaryFile, $contents) !== strlen($contents)
                || ! @chmod($temporaryFile, $existingMode & $maximumMode)
                || ! @rename($temporaryFile, $filename)) {
                throw new RuntimeException('Could not write '.basename($filename).' with the required permissions.');
            }
        } finally {
            if ($temporaryFile !== false && is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
        }
    }

    private function claudeConfig(string $existing, string $url): string
    {
        $configuration = trim($existing) === '' ? new stdClass : json_decode($existing, flags: JSON_THROW_ON_ERROR);

        if (! $configuration instanceof stdClass || (isset($configuration->mcpServers) && ! $configuration->mcpServers instanceof stdClass)) {
            throw new InvalidArgumentException('The project MCP configuration must contain an object of servers.');
        }

        $configuration->mcpServers ??= new stdClass;
        $server = $configuration->mcpServers->instituta ?? null;

        if ($server !== null) {
            if ($server instanceof stdClass && ($server->url ?? null) === $url && ($server->type ?? null) === 'http') {
                return $existing;
            }

            throw new InvalidArgumentException('The project already has a different Instituta MCP server.');
        }

        $configuration->mcpServers->instituta = ['type' => 'http', 'url' => $url];

        return json_encode($configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).'
';
    }

    private function codexConfig(string $existing, string $url): string
    {
        $managedStart = strpos($existing, self::TOML_START);
        $managedEnd = strpos($existing, self::TOML_END);
        $withoutManaged = $managedStart !== false && $managedEnd !== false && $managedEnd > $managedStart
            ? substr($existing, 0, $managedStart).substr($existing, $managedEnd + strlen(self::TOML_END))
            : $existing;

        if ($this->hasUnmanagedCodexServer($withoutManaged)) {
            throw new InvalidArgumentException('The project already configures an unmanaged Instituta MCP server.');
        }

        $quotedUrl = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->replaceBlock($existing, self::TOML_START, self::TOML_END, "[mcp_servers.instituta]
url = {$quotedUrl}");
    }

    /** Inspect TOML table and key paths without reformatting the user's configuration. */
    private function hasUnmanagedCodexServer(string $configuration): bool
    {
        $keyPart = <<<'REGEX'
        (?:"(?:\\[^\r\n]|[^"\\\r\n])*"|'[^'\r\n]*'|[A-Za-z0-9_-]+)
        REGEX;
        $keyPath = $keyPart.'(?:\h*\.\h*'.$keyPart.')*';
        $pattern = str_replace('<key-path>', $keyPath, <<<'REGEX'
        ~
            ^\h*(?:\[(?<array>\[)?\h*(?<table><key-path>)\h*\]\]?|(?<key><key-path>)\h*=)
          | (?:
                """(?:[^"\\]++|\\[\s\S]|"{1,2}(?!"))*+"{3,5}
              | '''(?:[^']++|'{1,2}(?!'))*+'{3,5}
              | "(?:[^"\\\r\n]++|\\[^\r\n])*+"
              | '[^'\r\n]*'
              | \#[^\r\n]*
            )(*SKIP)(*F)
        ~mx
        REGEX);

        if (preg_match_all($pattern, $configuration, $statements, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            throw new InvalidArgumentException('Could not inspect the existing Codex MCP server configuration.');
        }

        $table = [];

        foreach ($statements as $statement) {
            $declaresTable = $statement['table'] !== null;
            $declaredPath = $statement['table'] ?? $statement['key'];

            if ($declaredPath === null || preg_match_all('~'.$keyPart.'~', $declaredPath, $parts) === false) {
                throw new InvalidArgumentException('Could not inspect a key in the Codex project configuration.');
            }

            $keys = array_map($this->decodeCodexKey(...), $parts[0]);

            if ($declaresTable) {
                $table = $keys;
            } else {
                $keys = [...$table, ...$keys];
            }

            // A whole-value assignment closes the parent table. A declared server owns its subtree.
            if (array_slice($keys, 0, 2) === ['mcp_servers', 'instituta']
                || ($keys === ['mcp_servers'] && (! $declaresTable || $statement['array'] !== null))) {
                return true;
            }
        }

        return false;
    }

    private function decodeCodexKey(string $key): string
    {
        if (str_starts_with($key, "'")) {
            return substr($key, 1, -1);
        }

        if (! str_starts_with($key, '"')) {
            return $key;
        }

        // Unicode escapes allow a basic quoted key to spell an otherwise bare server name.
        return preg_replace_callback(
            '/\\\\(?:u([0-9a-fA-F]{4})|U([0-9a-fA-F]{8})|x([0-9a-fA-F]{2})|.)/',
            static function (array $escape): string {
                $codepoint = ltrim(($escape[1] ?? '').($escape[2] ?? '').($escape[3] ?? ''), '0');

                return $codepoint === '' ? $escape[0] : (mb_chr((int) hexdec($codepoint)) ?: $escape[0]);
            },
            substr($key, 1, -1),
        ) ?? $key;
    }

    private function replaceBlock(string $existing, string $start, string $end, string $content): string
    {
        $startOffset = strpos($existing, $start);
        $endOffset = strpos($existing, $end);
        $block = $start.'
'.$content.'
'.$end;

        if ($startOffset === false && $endOffset === false) {
            return ($existing === '' ? '' : rtrim($existing, '
').'

').$block.'
';
        }

        if ($startOffset === false || $endOffset === false || $endOffset < $startOffset
            || substr_count($existing, $start) !== 1 || substr_count($existing, $end) !== 1) {
            throw new InvalidArgumentException('The project contains an incomplete Instituta block.');
        }

        return substr_replace($existing, $block, $startOffset, $endOffset - $startOffset + strlen($end));
    }
}
