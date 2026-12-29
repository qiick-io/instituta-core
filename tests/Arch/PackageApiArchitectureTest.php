<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

arch('product code and tests use public Qiick package classes and constructors', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $names = new NodeFinder;
    $resolver = new NodeTraverser(new NameResolver);
    $root = dirname(__DIR__, 2);
    $files = new AppendIterator;
    foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'tests'] as $directory) {
        $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)));
    }
    $violations = [];
    $isInternal = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $nodes = $resolver->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
        foreach ($names->find($nodes, static fn (Node $node): bool => $node instanceof Name || $node instanceof GroupUse || $node instanceof New_) as $reference) {
            $classes = match (true) {
                $reference instanceof GroupUse => array_map(static fn ($import): string => $reference->prefix.'\\'.$import->name, $reference->uses),
                $reference instanceof Name => [(string) $reference],
                $reference instanceof New_ && $reference->class instanceof Name => [(string) $reference->class],
                default => [],
            };

            foreach ($classes as $class) {
                if (strncasecmp($class, 'Qiick\\', strlen('Qiick\\')) !== 0) {
                    continue;
                }

                $isConstructor = $reference instanceof New_;
                $symbol = $isConstructor ? $class.'::__construct' : $class;
                if (! array_key_exists($symbol, $isInternal)) {
                    try {
                        $reflection = new ReflectionClass($class);
                        $docblock = $isConstructor ? $reflection->getConstructor()?->getDocComment() : $reflection->getDocComment();
                        $isInternal[$symbol] = preg_match('/@internal\b/', $docblock ?: '') === 1;
                    } catch (ReflectionException) {
                        $isInternal[$symbol] = false;
                    }
                }

                if ($isInternal[$symbol]) {
                    $relativePath = substr($file->getPathname(), strlen($root) + 1);
                    $violations[$relativePath][$symbol] = true;
                }
            }
        }
    }

    // shortcut: qiick/laravel-access first-admin bootstrap needs the write context, remove when rc.12 provides a public writer.
    expect($violations)->toBe([
        'app/Services/Authorization/InstanceSuperAdminGroupService.php' => [
            'Qiick\\Access\\Resources\\ResourceRoleWriteContextService' => true,
        ],
    ]);
});
