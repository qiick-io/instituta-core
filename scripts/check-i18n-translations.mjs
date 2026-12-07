import { readdir, readFile } from 'node:fs/promises';
import { basename, extname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const sourceExtensions = new Set(['.js', '.jsx', '.ts', '.tsx']);
const requiredPluralForms = ['one', 'other'];

function getTranslationSegments(key) {
    const placeholder = '\u0000';
    const normalizedKey = key.replace(/\$\{[^}]+\}/g, placeholder);

    if (normalizedKey.includes('${')) {
        return null;
    }

    const segments = normalizedKey.split('.');

    if (
        segments.some(
            (segment) =>
                segment.includes(placeholder) && segment !== placeholder,
        )
    ) {
        return null;
    }

    return segments.map((segment) =>
        segment === placeholder ? null : segment,
    );
}

export function collectTranslationReferences(sourceText, sourceFilePath) {
    const translationCallPattern =
        /\bt\s*\(\s*(?:'((?:\\.|[^'\\])*)'|"((?:\\.|[^"\\])*)"|`((?:\\.|[^`\\])*)`)/gs;
    const references = [];

    for (const match of sourceText.matchAll(translationCallPattern)) {
        const key = match[1] ?? match[2] ?? match[3];

        if (key === undefined) {
            continue;
        }

        const segments = getTranslationSegments(key);

        if (segments === null) {
            continue;
        }

        const lineNumber = sourceText.slice(0, match.index).split('\n').length;
        references.push({ sourceFilePath, lineNumber, segments });
    }

    return references;
}

function getTranslationValue(translations, segments) {
    let value = translations;

    for (const segment of segments) {
        if (
            value === null ||
            typeof value !== 'object' ||
            !Object.hasOwn(value, segment)
        ) {
            return undefined;
        }

        value = value[segment];
    }

    return value;
}

function hasTranslationPath(translations, translationPath) {
    if (getTranslationValue(translations, translationPath) !== undefined) {
        return true;
    }

    const finalSegment = translationPath.at(-1);
    const parentTranslations = getTranslationValue(
        translations,
        translationPath.slice(0, -1),
    );

    if (
        finalSegment === undefined ||
        parentTranslations === null ||
        typeof parentTranslations !== 'object'
    ) {
        return false;
    }

    return requiredPluralForms.every((pluralForm) =>
        Object.hasOwn(parentTranslations, `${finalSegment}_${pluralForm}`),
    );
}

function expandTranslationSegments(translations, segments) {
    if (segments[0] === null) {
        return [];
    }

    let expandedSegments = [[]];

    for (const segment of segments) {
        if (segment !== null) {
            expandedSegments = expandedSegments.map((prefix) => [
                ...prefix,
                segment,
            ]);

            continue;
        }

        expandedSegments = expandedSegments
            .filter((prefix) => {
                const value = getTranslationValue(translations, prefix);

                return value !== null && typeof value === 'object';
            })
            .flatMap((prefix) => {
                const value = getTranslationValue(translations, prefix);

                return Object.keys(value).map((childKey) => [
                    ...prefix,
                    childKey,
                ]);
            });
    }

    if (!segments.includes(null)) {
        return expandedSegments;
    }

    return expandedSegments.filter((translationPath) =>
        hasTranslationPath(translations, translationPath),
    );
}

export function findMissingTranslationKeys(resourcesByLocale, references) {
    const englishTranslations = resourcesByLocale.en;

    if (!englishTranslations) {
        throw new Error('Missing English translation resources.');
    }

    const missingTranslations = [];

    for (const reference of references) {
        const translationPaths = expandTranslationSegments(
            englishTranslations,
            reference.segments,
        );

        for (const translationPath of translationPaths) {
            const key = translationPath.join('.');

            for (const [localeName, translations] of Object.entries(
                resourcesByLocale,
            )) {
                if (hasTranslationPath(translations, translationPath)) {
                    continue;
                }

                missingTranslations.push({
                    localeName,
                    key,
                    sourceFilePath: reference.sourceFilePath,
                    lineNumber: reference.lineNumber,
                });
            }
        }
    }

    return missingTranslations.sort(
        (first, second) =>
            first.localeName.localeCompare(second.localeName) ||
            first.key.localeCompare(second.key) ||
            first.sourceFilePath.localeCompare(second.sourceFilePath) ||
            first.lineNumber - second.lineNumber,
    );
}

async function findSourceFiles(directoryPath) {
    const directoryEntries = await readdir(directoryPath, {
        withFileTypes: true,
    });
    const sourceFilePaths = [];

    for (const directoryEntry of directoryEntries) {
        const entryPath = join(directoryPath, directoryEntry.name);

        if (directoryEntry.isDirectory()) {
            sourceFilePaths.push(...(await findSourceFiles(entryPath)));

            continue;
        }

        if (
            directoryEntry.isFile() &&
            sourceExtensions.has(extname(directoryEntry.name)) &&
            !/\.(test|spec)\.[^.]+$/.test(directoryEntry.name)
        ) {
            sourceFilePaths.push(entryPath);
        }
    }

    return sourceFilePaths;
}

async function checkTranslations(rootDirectoryPath) {
    const sourceDirectoryPath = join(rootDirectoryPath, 'resources', 'js');
    const localeDirectoryPath = join(sourceDirectoryPath, 'locales');
    const localeDirectoryEntries = await readdir(localeDirectoryPath, {
        withFileTypes: true,
    });
    const localeFileEntries = localeDirectoryEntries.filter(
        (directoryEntry) =>
            directoryEntry.isFile() && extname(directoryEntry.name) === '.json',
    );
    const resourcesByLocale = Object.fromEntries(
        await Promise.all(
            localeFileEntries.map(async (localeFileEntry) => {
                const localeName = basename(localeFileEntry.name, '.json');
                const localeFilePath = join(
                    localeDirectoryPath,
                    localeFileEntry.name,
                );
                const localeText = await readFile(localeFilePath, 'utf8');

                return [localeName, JSON.parse(localeText)];
            }),
        ),
    );
    const sourceFilePaths = await findSourceFiles(sourceDirectoryPath);
    const references = [];

    for (const sourceFilePath of sourceFilePaths) {
        const sourceText = await readFile(sourceFilePath, 'utf8');

        references.push(
            ...collectTranslationReferences(
                sourceText,
                relative(rootDirectoryPath, sourceFilePath),
            ),
        );
    }

    const missingTranslations = findMissingTranslationKeys(
        resourcesByLocale,
        references,
    );

    if (missingTranslations.length > 0) {
        const missingKeys = new Map();

        for (const missingTranslation of missingTranslations) {
            const missingKey = missingKeys.get(missingTranslation.key) ?? {
                localeNames: new Set(),
                locations: new Set(),
            };
            missingKey.localeNames.add(missingTranslation.localeName);
            missingKey.locations.add(
                `${missingTranslation.sourceFilePath}:${missingTranslation.lineNumber}`,
            );
            missingKeys.set(missingTranslation.key, missingKey);
        }

        for (const [key, missingKey] of [...missingKeys].sort(
            ([first], [second]) => first.localeCompare(second),
        )) {
            console.error(
                `"${key}" is missing from ${[...missingKey.localeNames].join(', ')} ` +
                    `(used at ${[...missingKey.locations].join(', ')})`,
            );
        }

        process.exitCode = 1;

        return;
    }

    const uniqueTranslationReferences = new Set(
        references.map(
            (reference) =>
                `${reference.sourceFilePath}:${reference.lineNumber}:` +
                reference.segments.map((segment) => segment ?? '*').join('.'),
        ),
    );

    console.log(
        `Checked ${uniqueTranslationReferences.size} translation references in ` +
            `${localeFileEntries.length} locales; all keys exist.`,
    );
}

if (
    process.argv[1] &&
    resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const rootDirectoryPath = resolve(process.argv[2] ?? process.cwd());

    await checkTranslations(rootDirectoryPath);
}
