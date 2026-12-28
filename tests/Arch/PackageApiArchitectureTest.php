<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

arch('product classes use public Access, MCP OAuth and Settings APIs', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $names = new NodeFinder;
    $resolver = new NodeTraverser(new NameResolver);
    $root = dirname(__DIR__, 2);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    $violations = [];
    $isInternal = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $nodes = $resolver->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
        foreach ($names->find($nodes, static fn (Node $node): bool => $node instanceof Name || $node instanceof GroupUse) as $reference) {
            $classes = $reference instanceof GroupUse
                ? array_map(static fn ($import): string => $reference->prefix.'\\'.$import->name, $reference->uses)
                : [(string) $reference];

            foreach ($classes as $class) {
                if (! preg_match('/^Qiick\\\\(?:Access|McpOAuth|Settings)\\\\/i', $class)) {
                    continue;
                }

                if (! array_key_exists($class, $isInternal)) {
                    try {
                        $docblock = (new ReflectionClass($class))->getDocComment();
                        $isInternal[$class] = preg_match('/@internal\b/', $docblock ?: '') === 1;
                    } catch (ReflectionException) {
                        $isInternal[$class] = false;
                    }
                }

                if ($isInternal[$class]) {
                    $relativePath = substr($file->getPathname(), strlen($root) + 1);
                    $violations[$relativePath][$class] = true;
                }
            }
        }
    }

    // shortcut: first-admin bootstrap until laravel-access exposes a public API, remove after the next access RC
    expect($violations)->toBe([
        'app/Services/Authorization/InstanceSuperAdminGroupService.php' => [
            'Qiick\\Access\\Resources\\ResourceRoleWriteContextService' => true,
        ],
    ]);
});
