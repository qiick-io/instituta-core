<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/database.php';
require __DIR__.'/SeedBrainFixtureAction.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
restore_exception_handler();
$database = performanceDatabase();
$manifestPath = $argv[1] ?? '';
$sectionCount = filter_var($argv[2] ?? '30000', FILTER_VALIDATE_INT);
$principalCount = filter_var($argv[3] ?? '50', FILTER_VALIDATE_INT);
$minimumSections = SeedBrainFixtureAction::ORGANISATIONS * SeedBrainFixtureAction::SOURCES_PER_ORGANISATION * SeedBrainFixtureAction::SECTIONS_PER_ITEM;

if ($manifestPath === '' || file_exists($manifestPath) || $sectionCount === false || $sectionCount < $minimumSections
    || $sectionCount > 50_000 || $sectionCount % SeedBrainFixtureAction::SECTIONS_PER_ITEM !== 0
    || $principalCount === false || $principalCount < 2 || $principalCount > 50) {
    throw new InvalidArgumentException("Usage: php scripts/performance/seed.php <new-manifest.json> [{$minimumSections}-50000 sections, multiple of 4] [2-50 principals]");
}

$server = $database->selectOne('SELECT DATABASE() AS selected_database, VERSION() AS version, @@sql_require_primary_key AS requires_primary_key');

if ($server->selected_database !== $database->getDatabaseName() || ! str_starts_with($server->version, '8.4.')
    || (int) $server->requires_primary_key !== 1 || $database->table('organisations')->exists()) {
    throw new RuntimeException('Seed a freshly migrated MySQL 8.4 database with sql_require_primary_key enabled.');
}

umask(0077);
$manifestFile = fopen($manifestPath, 'x');

if ($manifestFile === false) {
    throw new RuntimeException('Could not create the private fixture manifest.');
}

try {
    $manifest = (new SeedBrainFixtureAction)->execute($sectionCount, $principalCount);

    // Fresh migrations may mark the empty projection ready before bulk fixture writes bypass its observers.
    $indexCommand = 'instituta:index-mysql-keywords';
    if (isset($kernel->all()[$indexCommand])) {
        if ($kernel->call($indexCommand, ['--invalidate' => true, '--no-interaction' => true]) !== 0
            || $kernel->call($indexCommand, ['--no-interaction' => true]) !== 0
            || $database->table('mysql_keyword_sections')->count() !== $sectionCount) {
            throw new RuntimeException('The MySQL keyword index does not contain all fixture sections.');
        }
    }

    fwrite($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
} finally {
    fclose($manifestFile);
}

fwrite(STDERR, "Seeded $sectionCount sections and $principalCount credentials in {$manifest['database']}.\n");
