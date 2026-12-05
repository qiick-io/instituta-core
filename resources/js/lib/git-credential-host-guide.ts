/**
 * Short, host-specific token creation steps for the Integrations form (#496).
 * Copy lives in locale files under gitCredentials.guides.<id>.
 */
export type GitCredentialHostGuideId =
    | 'github'
    | 'gitlab'
    | 'gitea'
    | 'bitbucket'
    | 'generic';

export function gitCredentialHostGuideId(
    host: string,
): GitCredentialHostGuideId {
    const normalised = host.trim().toLowerCase();

    if (normalised === 'github.com') {
        return 'github';
    }

    if (
        normalised === 'gitlab.com' ||
        normalised.endsWith('.gitlab.com') ||
        normalised.includes('gitlab')
    ) {
        return 'gitlab';
    }

    if (
        normalised.includes('gitea') ||
        normalised.includes('forgejo') ||
        normalised.includes('codeberg.org')
    ) {
        return 'gitea';
    }

    if (
        normalised === 'bitbucket.org' ||
        normalised.endsWith('.bitbucket.org')
    ) {
        return 'bitbucket';
    }

    return 'generic';
}

/** Deep link to start a fine-grained GitHub PAT (resource owner chosen in the UI). */
export const GITHUB_FINE_GRAINED_TOKEN_URL =
    'https://github.com/settings/personal-access-tokens/new';
