<?php

declare(strict_types=1);

use App\Enums\SourceProviderEnum;

require __DIR__.'/../vendor/autoload.php';

// Require the behaviour fixtures and provider datasets in the actual test report.
// Group labels select tests, and alone do not prove that a provider exercised its runtime.
$revocation = 'it revokes a credential, hides and pauses its source, and refuses anonymous fallback';
$required = [
    'git' => [
        ['SourceSyncTest', 'it indexes a Git mirror with sanitised config, proxy and credential variables and LFS smudge disabled for every child'],
        ['GitCredentialsTest', $revocation.' with data set "dataset "git""'],
    ],
    'github' => [
        ['SourceSyncTest', 'it syncs a public GitHub repository without credentials and reports remote failures with data set "dataset "anonymous access""'],
        ['GitCredentialsTest', $revocation.' with data set "dataset "github""'],
        ['SourceAutoSyncTest', 'it queues an unforced sync for a correctly signed push webhook only'],
        ['SourceAutoSyncTest', 'it accepts a valid Standard Webhook and rejects expired timestamps and replays'],
    ],
    'local' => [
        ['SourceSyncTest', 'it syncs a local source and indexes fixture items'],
    ],
    'native' => [
        ['NativeProposalRoutingTest', 'it publishes an Explorer edit pinned to the displayed native revision'],
        ['NativeProposalRoutingTest', 'it returns a revision for every direct batch document and rolls back an invalid batch'],
    ],
];

$report = new DOMDocument;
if (! $report->load($argv[1], LIBXML_NONET)) {
    exit(1);
}

$passedFixtures = [];
foreach ($report->getElementsByTagName('testcase') as $test) {
    if ((int) $test->getAttribute('assertions') > 0
        && $test->getElementsByTagName('failure')->length === 0
        && $test->getElementsByTagName('error')->length === 0
        && $test->getElementsByTagName('skipped')->length === 0) {
        $passedFixtures[$test->getAttribute('class')][$test->getAttribute('name')] = true;
    }
}

$hasMissingFixtures = false;
foreach (SourceProviderEnum::cases() as $provider) {
    $fixtures = $required[$provider->value] ?? [];
    if ($fixtures === []) {
        fwrite(STDERR, "No runtime fixtures defined for connector provider {$provider->value}.\n");
        $hasMissingFixtures = true;
    }

    foreach ($fixtures as [$class, $test]) {
        if (! isset($passedFixtures['Tests\\Feature\\'.$class][$test])) {
            fwrite(STDERR, "Missing passing {$provider->value} runtime fixture: {$class} {$test}\n");
            $hasMissingFixtures = true;
        }
    }
}

exit($hasMissingFixtures ? 1 : 0);
