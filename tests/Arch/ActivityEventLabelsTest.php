<?php

declare(strict_types=1);

use App\Services\FilterableActivityEventsService;
use Illuminate\Filesystem\Filesystem;

it('labels every recorded activity event in every shipped locale', function (): void {
    $files = new Filesystem;
    $root = dirname(__DIR__, 2);
    $eventNames = FilterableActivityEventsService::all();

    // Catch literals written outside the registry as well as additions to the registry itself.
    foreach ($files->allFiles($root.'/app') as $sourceFile) {
        $source = $sourceFile->getContents();
        preg_match_all("/->event\\(\\s*'([a-z][a-z0-9_.-]*)'\\s*\\)/", $source, $directEvents);
        preg_match_all("/->log(?:Durably)?\\(\\s*'[a-z-]+',\\s*'([a-z][a-z0-9_.-]*)',/", $source, $explicitEvents);
        preg_match_all("/function auditEvent\\(\\): string\\s*\\{\\s*return '([a-z][a-z0-9_.-]*)';/", $source, $toolEvents);
        $eventNames = [...$eventNames, ...$directEvents[1], ...$explicitEvents[1], ...$toolEvents[1]];
    }

    $missingLabels = [];
    $catalogues = $files->glob($root.'/resources/js/locales/*.json');

    expect($catalogues)->not->toBeEmpty();

    foreach ($catalogues as $catalogue) {
        $translations = json_decode($files->get($catalogue), true, flags: JSON_THROW_ON_ERROR);

        foreach (array_unique($eventNames) as $eventName) {
            $label = data_get($translations, 'activity.events.'.$eventName);

            if (! is_string($label) || trim($label) === '' || $label === $eventName) {
                $missingLabels[] = basename($catalogue).' '.$eventName;
            }
        }
    }

    expect($missingLabels)->toBe([]);
});
