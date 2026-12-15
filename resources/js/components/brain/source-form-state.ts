/**
 * Pure helpers for the source edit/create drawer so open hydration never leaves
 * Inertia's useForm dirty from host-matching credential normalisation.
 */

export type SourceFormValues = {
    name: string;
    provider: string;
    remote_url: string;
    local_path: string;
    ref: string;
    path: string;
    adapter: string;
    default_visibility: string;
    is_shared: boolean;
    sync_interval_minutes: string;
    git_credential_id: string;
};

export type SourceFormSeedRow = {
    name: string;
    provider: string;
    remote_url: string | null;
    local_path: string | null;
    ref: string | null;
    path: string | null;
    adapter: string;
    default_visibility: string;
    is_shared: boolean;
    sync_interval_minutes: number | null;
    git_credential_id: string | null;
};

export type SourceFormDraft = {
    remoteUrl: string;
    gitCredentialId: string;
    provider: 'git' | 'github';
};

export const EMPTY_SOURCE_FORM: SourceFormValues = {
    name: '',
    provider: 'github',
    remote_url: '',
    local_path: '',
    ref: 'main',
    path: '',
    adapter: 'instituta',
    default_visibility: 'internal',
    is_shared: false,
    sync_interval_minutes: '',
    git_credential_id: '',
};

/** Keys shown in the move save-first hint, in form order. */
export const SOURCE_FORM_DIRTY_FIELD_ORDER = [
    'name',
    'provider',
    'remote_url',
    'local_path',
    'ref',
    'git_credential_id',
    'path',
    'adapter',
    'default_visibility',
    'sync_interval_minutes',
    'is_shared',
] as const satisfies ReadonlyArray<keyof SourceFormValues>;

export type SourceFormDirtyFieldKey =
    (typeof SOURCE_FORM_DIRTY_FIELD_ORDER)[number];

/**
 * Host-matching credential selection: keep a still-valid choice, otherwise pick
 * the only host match or clear. Must run inside the hydrate payload so the
 * value is already in defaults when the drawer opens.
 */
export function resolveHostGitCredentialId(
    selected: string,
    isLocal: boolean,
    matchingCredentialIds: readonly string[],
): string {
    if (matchingCredentialIds.includes(selected)) {
        return selected;
    }

    if (!isLocal && matchingCredentialIds.length === 1) {
        return matchingCredentialIds[0] ?? '';
    }

    return '';
}

/** Hosts whose credentials apply to an HTTPS remote URL. */
export function remoteUrlHost(remoteUrl: string): string {
    try {
        return new URL(remoteUrl).hostname.toLowerCase();
    } catch {
        return '';
    }
}

export function matchingGitCredentialIds(
    remoteUrl: string,
    credentials: ReadonlyArray<{ id: string; host: string }>,
): string[] {
    const host = remoteUrlHost(remoteUrl);

    if (host === '') {
        return [];
    }

    return credentials
        .filter((credential) => credential.host.toLowerCase() === host)
        .map((credential) => credential.id);
}

/** Builds the form values for create or edit, with credential already resolved. */
export function buildSourceFormValues(
    editing: SourceFormSeedRow | null,
    draft: SourceFormDraft | null | undefined,
    credentials: ReadonlyArray<{ id: string; host: string }>,
): SourceFormValues {
    const base: SourceFormValues = editing
        ? {
              name: editing.name,
              provider: editing.provider,
              remote_url: editing.remote_url ?? '',
              local_path: editing.local_path ?? '',
              ref: editing.ref ?? '',
              path: editing.path ?? '',
              adapter: editing.adapter,
              default_visibility: editing.default_visibility,
              is_shared: editing.is_shared,
              sync_interval_minutes:
                  editing.sync_interval_minutes === null
                      ? '0'
                      : String(editing.sync_interval_minutes),
              git_credential_id: editing.git_credential_id ?? '',
          }
        : {
              ...EMPTY_SOURCE_FORM,
              ...(draft && {
                  provider: draft.provider,
                  remote_url: draft.remoteUrl,
                  git_credential_id: draft.gitCredentialId,
              }),
          };

    const isLocal = base.provider === 'local';

    return {
        ...base,
        git_credential_id: resolveHostGitCredentialId(
            base.git_credential_id,
            isLocal,
            matchingGitCredentialIds(base.remote_url, credentials),
        ),
    };
}

/** Field keys whose current values differ from the last seeded defaults. */
export function sourceFormDirtyFieldKeys(
    data: SourceFormValues,
    defaults: SourceFormValues,
): SourceFormDirtyFieldKey[] {
    return SOURCE_FORM_DIRTY_FIELD_ORDER.filter(
        (field) => data[field] !== defaults[field],
    );
}
