import { describe, expect, it } from 'vite-plus/test';
import {
    buildSourceFormValues,
    resolveHostGitCredentialId,
    sourceFormDirtyFieldKeys,
    type SourceFormSeedRow,
} from './source-form-state';

const CREDENTIAL_ID = '11111111-1111-4111-8111-111111111111';
const OTHER_ID = '22222222-2222-4222-8222-222222222222';

const githubSource: SourceFormSeedRow = {
    name: 'App Ui',
    provider: 'github',
    remote_url: 'https://github.com/qiick-io/app-ui',
    local_path: null,
    ref: 'develop',
    path: 'docs',
    adapter: 'instituta',
    default_visibility: 'internal',
    is_shared: false,
    sync_interval_minutes: null,
    git_credential_id: null,
};

describe('resolveHostGitCredentialId', () => {
    it('keeps a credential that still matches the host', () => {
        expect(
            resolveHostGitCredentialId(CREDENTIAL_ID, false, [
                CREDENTIAL_ID,
                OTHER_ID,
            ]),
        ).toBe(CREDENTIAL_ID);
    });

    it('picks the only host match when nothing is selected', () => {
        expect(resolveHostGitCredentialId('', false, [CREDENTIAL_ID])).toBe(
            CREDENTIAL_ID,
        );
    });

    it('replaces a non-matching selection with the only host credential', () => {
        expect(
            resolveHostGitCredentialId(OTHER_ID, false, [CREDENTIAL_ID]),
        ).toBe(CREDENTIAL_ID);
    });

    it('clears a non-matching selection when the host has zero or several credentials', () => {
        expect(resolveHostGitCredentialId(OTHER_ID, false, [])).toBe('');
        expect(
            resolveHostGitCredentialId(OTHER_ID, false, [
                CREDENTIAL_ID,
                '33333333-3333-4333-8333-333333333333',
            ]),
        ).toBe('');
    });
});

describe('buildSourceFormValues', () => {
    it('hydrates an organisation git source with the sole host credential already applied', () => {
        const values = buildSourceFormValues(githubSource, null, [
            { id: CREDENTIAL_ID, host: 'github.com' },
        ]);

        expect(values.git_credential_id).toBe(CREDENTIAL_ID);
        expect(values.sync_interval_minutes).toBe('0');
        expect(values.ref).toBe('develop');
        expect(sourceFormDirtyFieldKeys(values, values)).toEqual([]);
    });

    it('leaves the form clean when the stored credential already matches', () => {
        const values = buildSourceFormValues(
            { ...githubSource, git_credential_id: CREDENTIAL_ID },
            null,
            [{ id: CREDENTIAL_ID, host: 'github.com' }],
        );

        expect(values.git_credential_id).toBe(CREDENTIAL_ID);
        expect(sourceFormDirtyFieldKeys(values, { ...values })).toEqual([]);
    });

    it('names only the fields that differ from the seeded defaults', () => {
        const defaults = buildSourceFormValues(githubSource, null, []);
        const edited = { ...defaults, name: 'App UI', ref: 'main' };

        expect(sourceFormDirtyFieldKeys(edited, defaults)).toEqual([
            'name',
            'ref',
        ]);
    });
});
