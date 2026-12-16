/**
 * ASCII slug matching Laravel `Str::slug` defaults (separator `-`, lowercase).
 * Transliterates common accents via NFD, maps `@` → `at`, collapses non-alnum to `-`.
 *
 * Matches `@qiick/slugify` from qiick-io/app-ui#471 (host copy until the next app-ui pin).
 */
export function slugify(value: string): string {
    return value
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replaceAll('@', 'at')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}
