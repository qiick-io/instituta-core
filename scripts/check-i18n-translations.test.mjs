import assert from 'node:assert/strict';
import test from 'node:test';
import {
    collectTranslationReferences,
    findMissingTranslationKeys,
} from './check-i18n-translations.mjs';

void test('collects literal and interpolated translation keys', () => {
    assert.deepEqual(
        collectTranslationReferences(
            "t('unsavedChanges.title');\nt(`providers.${provider}`);",
            'resources/js/components/source-form.tsx',
        ),
        [
            {
                sourceFilePath: 'resources/js/components/source-form.tsx',
                lineNumber: 1,
                segments: ['unsavedChanges', 'title'],
            },
            {
                sourceFilePath: 'resources/js/components/source-form.tsx',
                lineNumber: 2,
                segments: ['providers', null],
            },
        ],
    );
});

void test('finds static and interpolated keys missing from a locale', () => {
    const resourcesByLocale = {
        en: {
            unsavedChanges: {
                title: 'Unsaved changes',
            },
            providers: {
                git: 'Git',
                github: 'GitHub',
            },
        },
        it: {
            unsavedChanges: {
                title: 'Modifiche non salvate',
            },
            providers: {
                github: 'GitHub',
            },
        },
    };
    const references = [
        {
            sourceFilePath: 'resources/js/components/guard.tsx',
            lineNumber: 4,
            segments: ['unsavedChanges', 'title'],
        },
        {
            sourceFilePath: 'resources/js/components/source-form.tsx',
            lineNumber: 8,
            segments: ['providers', null],
        },
    ];

    assert.deepEqual(
        findMissingTranslationKeys(resourcesByLocale, references),
        [
            {
                localeName: 'it',
                key: 'providers.git',
                sourceFilePath: 'resources/js/components/source-form.tsx',
                lineNumber: 8,
            },
        ],
    );
});

void test('passes when every referenced key exists in each locale', () => {
    const resourcesByLocale = {
        en: { unsavedChanges: { title: 'Unsaved changes' } },
        it: { unsavedChanges: { title: 'Modifiche non salvate' } },
    };

    assert.deepEqual(
        findMissingTranslationKeys(resourcesByLocale, [
            {
                sourceFilePath: 'resources/js/components/guard.tsx',
                lineNumber: 4,
                segments: ['unsavedChanges', 'title'],
            },
        ]),
        [],
    );
});

void test('accepts complete plural variants and rejects incomplete variants', () => {
    const reference = {
        sourceFilePath: 'resources/js/components/filter-bar.tsx',
        lineNumber: 5,
        segments: ['filterBar', 'activeCount'],
    };

    assert.deepEqual(
        findMissingTranslationKeys(
            {
                en: {
                    filterBar: {
                        activeCount_one: 'One filter',
                        activeCount_other: 'Filters',
                    },
                },
                it: {
                    filterBar: {
                        activeCount_one: 'Un filtro',
                        activeCount_other: 'Filtri',
                    },
                },
            },
            [reference],
        ),
        [],
    );
    assert.deepEqual(
        findMissingTranslationKeys(
            {
                en: {
                    filterBar: {
                        activeCount_one: 'One filter',
                        activeCount_other: 'Filters',
                    },
                },
                it: { filterBar: { activeCount_other: 'Filtri' } },
            },
            [reference],
        ),
        [
            {
                localeName: 'it',
                key: 'filterBar.activeCount',
                sourceFilePath: 'resources/js/components/filter-bar.tsx',
                lineNumber: 5,
            },
        ],
    );
});

void test('skips dynamic keys without a translatable English namespace', () => {
    assert.deepEqual(
        findMissingTranslationKeys(
            {
                en: { common: { title: 'Title' } },
                it: { common: { title: 'Titolo' } },
            },
            [
                {
                    sourceFilePath: 'resources/js/components/registry-page.tsx',
                    lineNumber: 4,
                    segments: [null, 'title'],
                },
            ],
        ),
        [],
    );
});

void test('only checks interpolated paths that exist in the English locale', () => {
    const resourcesByLocale = {
        en: {
            errors: {
                404: { title: 'Not found' },
                dashboard: 'Back to dashboard',
            },
        },
        it: {
            errors: {
                404: { title: 'Non trovato' },
                dashboard: 'Torna alla dashboard',
            },
        },
    };

    assert.deepEqual(
        findMissingTranslationKeys(resourcesByLocale, [
            {
                sourceFilePath: 'resources/js/pages/error-page.tsx',
                lineNumber: 8,
                segments: ['errors', null, 'title'],
            },
        ]),
        [],
    );
});
