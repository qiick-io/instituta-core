<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Rules\DirectRegistry;

arch('product code and tests use public Qiick package classes and methods', function (): void {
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
    $filesWithPotentialInternalCalls = [];
    $internalMethodsByClass = [];

    $isMethodCall = static fn (Node $node): bool => $node instanceof MethodCall
        || $node instanceof NullsafeMethodCall || $node instanceof StaticCall;

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $nodes = $resolver->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
        $fileInternalMethods = [];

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
                        if (! $isConstructor && ! $isInternal[$symbol]) {
                            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                                if (preg_match('/@internal\b/', $method->getDocComment() ?: '') === 1) {
                                    $internalMethodsByClass[$class][strtolower($method->getName())] = true;
                                }
                            }
                        }
                    } catch (ReflectionException) {
                        $isInternal[$symbol] = false;
                    }
                }

                if ($isInternal[$symbol]) {
                    $relativePath = substr($file->getPathname(), strlen($root) + 1);
                    $violations[$relativePath][$symbol] = true;
                }

                $fileInternalMethods += $internalMethodsByClass[$class] ?? [];
            }
        }

        if ($names->findFirst($nodes, static fn (Node $node): bool => $isMethodCall($node)
            && $node->name instanceof Identifier
            && isset($fileInternalMethods[strtolower($node->name->toString())])) !== null) {
            $filesWithPotentialInternalCalls[$file->getPathname()] = $fileInternalMethods;
        }
    }

    // Let PHPStan resolve receiver types for dependency injection, locals and container calls.
    // Restrict analysis to calls that match an internal method of a referenced package class.
    $paths = array_keys($filesWithPotentialInternalCalls);
    $analysis = (new ContainerFactory($root))->create(
        sys_get_temp_dir().'/instituta-package-api-phpstan',
        [],
        $paths,
        composerAutoloaderProjectPaths: [$root],
    );
    $analyser = $analysis->getByType(FileAnalyser::class);
    $analysis->getService('pathRoutingParser')->setAnalysedFiles($paths);
    $analysedFiles = array_fill_keys($paths, true);
    $rules = new DirectRegistry([]);
    $collectors = new CollectorRegistry([]);

    foreach ($filesWithPotentialInternalCalls as $path => $internalMethodNames) {
        $result = $analyser->analyseFile($path, $analysedFiles, $rules, $collectors, static function (Node $node, Scope $scope) use ($isMethodCall, $internalMethodNames, $root, &$violations): void {
            if (! $isMethodCall($node) || ! $node->name instanceof Identifier
                || ! isset($internalMethodNames[strtolower($node->name->toString())])) {
                return;
            }

            $type = match (true) {
                $node instanceof StaticCall && $node->class instanceof Name => $scope->resolveTypeByName($node->class),
                $node instanceof StaticCall => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
                default => $scope->getType($node->var),
            };

            foreach ($type->getObjectClassReflections() as $class) {
                if (! $class->hasNativeMethod($node->name->toString())) {
                    continue;
                }

                $method = $class->getNativeMethod($node->name->toString());
                $declaringClass = $method->getDeclaringClass()->getName();
                if (str_starts_with($declaringClass, 'Qiick\\') && $method->isInternal()->yes()) {
                    $relativePath = substr($scope->getFile(), strlen($root) + 1);
                    $violations[$relativePath][$declaringClass.'::'.$method->getName()] = true;
                }
            }
        });

        expect($result->getErrors())->toBe([]);
    }

    // Test-only until laravel-access rc.13 provides public Testing fixtures.
    $allowedTestClasses = [
        'Qiick\\Access\\StepUp\\StepUpSessionService' => true,
        'Qiick\\Access\\StepUp\\StepUpStateService' => true,
        'Qiick\\Access\\StepUp\\StepUpStoreService' => true,
    ];

    foreach ($violations as $path => $symbols) {
        if (str_starts_with($path, 'tests/')) {
            $violations[$path] = array_diff_key($symbols, $allowedTestClasses);
        }
    }

    expect(array_filter($violations))->toBe([]);
});
