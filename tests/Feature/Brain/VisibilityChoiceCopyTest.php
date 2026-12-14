<?php

declare(strict_types=1);

/**
 * Keeps the Public / Internal / Restricted radio meanings filled in every locale
 * so the Add source and visibility pickers never ship empty descriptions (#649).
 */
it('defines visibility meanings and help in every locale', function (): void {
    $requiredKeys = [
        'brain.sources.visibilities.public',
        'brain.sources.visibilities.internal',
        'brain.sources.visibilities.restricted',
        'brain.sources.visibilityMeanings.public',
        'brain.sources.visibilityMeanings.internal',
        'brain.sources.visibilityMeanings.restricted',
        'brain.sources.visibilityHelp.label',
        'brain.sources.visibilityHelp.text',
        'brain.access.followsRole',
        'brain.access.followsRoleDescription',
    ];

    foreach (['en', 'it', 'de'] as $locale) {
        $translations = json_decode(
            (string) file_get_contents(resource_path("js/locales/{$locale}.json")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($requiredKeys as $key) {
            expect(data_get($translations, $key))
                ->toBeString()
                ->not->toBeEmpty("Missing {$key} in {$locale}");
        }

        $help = (string) data_get($translations, 'brain.sources.visibilityHelp.text');

        expect($help)->toContain(match ($locale) {
            'en' => 'Which one should I pick?',
            'it' => 'Quale scegliere?',
            'de' => 'Welche Wahl?',
        })->and($help)->toContain(match ($locale) {
            'en' => 'frontmatter',
            'it' => 'frontmatter',
            'de' => 'Frontmatter',
        });
    }
});
