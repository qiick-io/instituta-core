import { useForm } from '@inertiajs/react';
import { useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import SourcesController from '@/actions/App/Http/Controllers/Brain/SourcesController';
import { Combobox } from '@/components/admin/combobox';
import {
    SourceTrustSection,
    type SourceTrustRow,
} from '@/components/brain/source-trust-section';
import { SourcePersonalDataSection } from '@/components/brain/source-personal-data-section';
import type { SourcePersonalDataRow } from '@/components/brain/source-personal-data-section';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { STRING_LIMITS } from '@/lib/string-limits';

const PROVIDERS = ['local', 'git', 'github'] as const;
const ADAPTERS = [
    'instituta',
    'basic-memory',
    'markdown',
    'shadcn-registry',
] as const;
const VISIBILITIES = ['public', 'internal', 'restricted'] as const;

export type SourceGitCredentialOption = {
    id: string;
    name: string;
    host: string;
    expires_at: string;
};

export type SourceFormRow = {
    id: string;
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

type SourceForm = {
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

const EMPTY_SOURCE_FORM: SourceForm = {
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

type SourceFormTextKey = 'name' | 'remote_url' | 'local_path' | 'ref' | 'path';
type SourceFormSelectKey = 'provider' | 'adapter' | 'default_visibility';

/** Labelled text input bound to one SourceForm string field. */
function SourceFormTextField({
    formKey,
    label,
    value,
    error,
    onChange,
    isRequired = false,
    hint,
    placeholder,
    isMono = false,
}: {
    formKey: SourceFormTextKey;
    label: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
    isRequired?: boolean;
    hint?: string;
    placeholder?: string;
    isMono?: boolean;
}) {
    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={`source_${formKey}`}>
                {label}
                {isRequired ? ' *' : ''}
            </FieldLabel>
            <Input
                id={`source_${formKey}`}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                required={isRequired}
                maxLength={STRING_LIMITS.NAME}
                placeholder={placeholder}
                className={isMono ? 'font-mono text-sm' : undefined}
                aria-invalid={error ? true : undefined}
                aria-describedby={`source-${formKey}-hint source-${formKey}-error`}
            />
            {hint ? (
                <FieldDescription id={`source-${formKey}-hint`}>
                    {hint}
                </FieldDescription>
            ) : null}
            <FieldError id={`source-${formKey}-error`}>{error}</FieldError>
        </Field>
    );
}

/** Short Select bound to one SourceForm enum-like string field (F50). */
function SourceFormSelectField({
    formKey,
    label,
    value,
    error,
    values,
    labelFor,
    onChange,
}: {
    formKey: SourceFormSelectKey;
    label: string;
    value: string;
    error?: string;
    values: readonly string[];
    labelFor: (value: string) => string;
    onChange: (value: string) => void;
}) {
    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={`source_${formKey}`}>{label} *</FieldLabel>
            <Select
                name={formKey}
                required
                value={value}
                onValueChange={onChange}
            >
                <SelectTrigger
                    id={`source_${formKey}`}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={
                        error ? `source-${formKey}-error` : undefined
                    }
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {values.map((optionValue) => (
                        <SelectItem key={optionValue} value={optionValue}>
                            {labelFor(optionValue)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldError id={`source-${formKey}-error`}>{error}</FieldError>
        </Field>
    );
}

/** Host-matching credential picker for HTTPS Git remotes (#492). */
function SourceGitCredentialField({
    value,
    error,
    credentials,
    canManageGitCredentials,
    onChange,
}: {
    value: string;
    error?: string;
    credentials: SourceGitCredentialOption[];
    canManageGitCredentials: boolean;
    onChange: (credentialId: string) => void;
}) {
    const { t } = useTranslation();
    const credentialOptions = useMemo(
        () => [
            {
                value: '',
                label: t('brain.sources.gitCredentialNone'),
            },
            ...credentials.map((credential) => ({
                value: credential.id,
                label: t('brain.sources.gitCredentialOption', {
                    name: credential.name,
                }),
            })),
        ],
        [credentials, t],
    );

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor="source_git_credential_id">
                {t('brain.sources.fieldGitCredential')}
            </FieldLabel>
            <Combobox
                id="source_git_credential_id"
                name="git_credential_id"
                options={credentialOptions}
                value={value}
                onValueChange={onChange}
                aria-invalid={error ? true : undefined}
                aria-describedby={
                    error
                        ? 'source-git-credential-hint source-git-credential-error'
                        : 'source-git-credential-hint'
                }
                className="w-full"
            />
            <FieldDescription id="source-git-credential-hint">
                {canManageGitCredentials
                    ? t('brain.sources.gitCredentialHintManage')
                    : t('brain.sources.gitCredentialHint')}
            </FieldDescription>
            <FieldError id="source-git-credential-error">{error}</FieldError>
        </Field>
    );
}

/**
 * Drawer form to add or edit a source (#201), copied from the client form drawer. The server
 * checks the never-ingest denylist and returns refusals as field errors.
 */
export function SourceFormDrawer({
    editing,
    trustRow,
    open,
    onCancel,
    onSuccess,
    gitCredentials = [],
    canManageGitCredentials = false,
    onOfferCredential,
}: {
    editing: SourceFormRow | null;
    trustRow: (SourceTrustRow & SourcePersonalDataRow) | null;
    open: boolean;
    onCancel: () => void;
    onSuccess: () => void;
    gitCredentials?: SourceGitCredentialOption[];
    canManageGitCredentials?: boolean;
    onOfferCredential?: (host: string, remoteUrl: string) => void;
}) {
    const { t } = useTranslation();
    const form = useForm<SourceForm>({ ...EMPTY_SOURCE_FORM });
    const isCreate = editing === null;
    const isLocal = form.data.provider === 'local';
    const remoteHost = (() => {
        try {
            return new URL(form.data.remote_url).hostname.toLowerCase();
        } catch {
            return '';
        }
    })();
    const matchingCredentials = gitCredentials.filter(
        (credential) => credential.host.toLowerCase() === remoteHost,
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        const payload: SourceForm = editing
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
            : { ...EMPTY_SOURCE_FORM };
        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open]);

    const submit = (): void => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSuccess();
            },
        };

        if (editing) {
            form.put(SourcesController.update.url(editing.id), options);
        } else {
            form.post(SourcesController.store.url(), options);
        }
    };

    return (
        <DrawerContent className="overflow-clip">
            <DrawerHeader>
                <DrawerTitle>
                    {isCreate
                        ? t('brain.sources.createTitle')
                        : t('brain.sources.editTitle')}
                </DrawerTitle>
                <DrawerDescription>
                    {t('brain.sources.formDescription')}
                </DrawerDescription>
            </DrawerHeader>

            <form
                className="flex min-h-0 flex-1 flex-col overflow-clip"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                <DrawerBody>
                    <FieldGroup className="gap-4">
                        <SourceFormTextField
                            formKey="name"
                            label={t('brain.sources.colName')}
                            value={form.data.name}
                            error={form.errors.name}
                            onChange={(value) => form.setData('name', value)}
                            isRequired
                        />
                        {trustRow ? (
                            <>
                                <SourceTrustSection source={trustRow} />
                                <SourcePersonalDataSection source={trustRow} />
                            </>
                        ) : null}
                        <SourceFormSelectField
                            formKey="provider"
                            label={t('brain.sources.colProvider')}
                            value={form.data.provider}
                            error={form.errors.provider}
                            values={PROVIDERS}
                            labelFor={(value) =>
                                t(`brain.sources.providers.${value}`)
                            }
                            onChange={(value) =>
                                form.setData('provider', value)
                            }
                        />
                        {isLocal ? (
                            <SourceFormTextField
                                formKey="local_path"
                                label={t('brain.sources.fieldLocalPath')}
                                value={form.data.local_path}
                                error={form.errors.local_path}
                                onChange={(value) =>
                                    form.setData('local_path', value)
                                }
                                isRequired
                                isMono
                                hint={t('brain.sources.localPathHint')}
                            />
                        ) : (
                            <SourceFormTextField
                                formKey="remote_url"
                                label={t('brain.sources.fieldRemoteUrl')}
                                value={form.data.remote_url}
                                error={form.errors.remote_url}
                                onChange={(value) =>
                                    form.setData('remote_url', value)
                                }
                                isRequired
                                isMono
                                placeholder="https://github.com/acme/brain"
                            />
                        )}
                        {isLocal ? null : (
                            <SourceFormTextField
                                formKey="ref"
                                label={t('brain.sources.fieldRef')}
                                value={form.data.ref}
                                error={form.errors.ref}
                                onChange={(value) => form.setData('ref', value)}
                                isMono
                                placeholder="main"
                            />
                        )}
                        {isLocal ? null : (
                            <>
                                <SourceGitCredentialField
                                    value={form.data.git_credential_id}
                                    error={form.errors.git_credential_id}
                                    credentials={matchingCredentials}
                                    canManageGitCredentials={
                                        canManageGitCredentials
                                    }
                                    onChange={(credentialId) =>
                                        form.setData(
                                            'git_credential_id',
                                            credentialId,
                                        )
                                    }
                                />
                                {canManageGitCredentials &&
                                matchingCredentials.length === 0 &&
                                remoteHost !== '' &&
                                onOfferCredential ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('gitCredentials.offer.fromForm')}{' '}
                                        <button
                                            type="button"
                                            className="text-primary underline-offset-4 hover:underline"
                                            onClick={() =>
                                                onOfferCredential(
                                                    remoteHost,
                                                    form.data.remote_url,
                                                )
                                            }
                                        >
                                            {t('gitCredentials.offer.add')}
                                        </button>
                                    </p>
                                ) : null}
                            </>
                        )}
                        <SourceFormTextField
                            formKey="path"
                            label={t('brain.sources.fieldPath')}
                            value={form.data.path}
                            error={form.errors.path}
                            onChange={(value) => form.setData('path', value)}
                            isMono
                            hint={t('brain.sources.pathHint')}
                        />
                        <SourceFormSelectField
                            formKey="adapter"
                            label={t('brain.sources.fieldAdapter')}
                            value={form.data.adapter}
                            error={form.errors.adapter}
                            values={ADAPTERS}
                            labelFor={(value) =>
                                t(`brain.sources.adapters.${value}`)
                            }
                            onChange={(value) => form.setData('adapter', value)}
                        />
                        <SourceFormSelectField
                            formKey="default_visibility"
                            label={t('brain.sources.fieldVisibility')}
                            value={form.data.default_visibility}
                            error={form.errors.default_visibility}
                            values={VISIBILITIES}
                            labelFor={(value) =>
                                t(`brain.sources.visibilities.${value}`)
                            }
                            onChange={(value) =>
                                form.setData('default_visibility', value)
                            }
                        />

                        <Field
                            data-invalid={
                                form.errors.sync_interval_minutes
                                    ? true
                                    : undefined
                            }
                        >
                            <FieldLabel htmlFor="source_sync_interval_minutes">
                                {t('brain.sources.fieldSyncInterval')}
                            </FieldLabel>
                            <Input
                                id="source_sync_interval_minutes"
                                type="number"
                                min={0}
                                max={1440}
                                value={form.data.sync_interval_minutes}
                                onChange={(event) =>
                                    form.setData(
                                        'sync_interval_minutes',
                                        event.target.value,
                                    )
                                }
                                aria-describedby="source-sync-interval-hint"
                            />
                            <FieldDescription id="source-sync-interval-hint">
                                {t('brain.sources.syncIntervalHint')}
                            </FieldDescription>
                            <FieldError>
                                {form.errors.sync_interval_minutes}
                            </FieldError>
                        </Field>

                        <Field orientation="horizontal">
                            <Checkbox
                                id="source_is_shared"
                                checked={form.data.is_shared}
                                onCheckedChange={(checked) =>
                                    form.setData('is_shared', checked === true)
                                }
                            />
                            <FieldLabel htmlFor="source_is_shared">
                                {t('brain.sources.fieldShared')}
                            </FieldLabel>
                        </Field>
                    </FieldGroup>
                </DrawerBody>

                <DrawerFooter className="flex flex-row justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {isCreate
                            ? t('brain.sources.saveCreate')
                            : t('brain.sources.saveEdit')}
                    </Button>
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
