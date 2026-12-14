import type { InertiaFormProps } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import {
    SourcePersonalDataSection,
    type SourcePersonalDataRow,
} from '@/components/brain/source-personal-data-section';
import {
    SourceTrustSection,
    type SourceTrustRow,
} from '@/components/brain/source-trust-section';
import { ChoiceCards } from '@/components/choice-cards';
import { ExternalLink } from '@/components/external-link';
import type {
    SourceForm,
    SourceGitCredentialOption,
} from './source-form-drawer';
import { Checkbox } from '@/components/ui/checkbox';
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
import {
    visibilityChoiceCards,
    visibilityFieldHelp,
} from '@/lib/visibility-choices';
import { index as repositoriesIndex } from '@/routes/repositories';

const PROVIDERS = ['local', 'git', 'github'] as const;
const ADAPTERS = [
    'instituta',
    'basic-memory',
    'markdown',
    'shadcn-registry',
] as const;

export type SourceSettingsRow = SourceTrustRow & SourcePersonalDataRow;

/** Host-matching credential picker for HTTPS Git remotes (#492). */
function SourceGitCredentialField({
    value,
    error,
    credentials,
    onChange,
}: {
    value: string;
    error?: string;
    credentials: SourceGitCredentialOption[];
    onChange: (credentialId: string) => void;
}) {
    const { t } = useTranslation();
    const credentialField = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (error) {
            credentialField.current
                ?.querySelector<HTMLButtonElement>('[role="combobox"]')
                ?.focus();
        }
    }, [error]);

    const options = [
        { value: '', label: t('brain.sources.gitCredentialNone') },
        ...credentials.map((credential) => ({
            value: credential.id,
            label: credential.name,
        })),
    ];

    return (
        <Field ref={credentialField} data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor="source_git_credential_id">
                {t('brain.sources.fieldGitCredential')}
            </FieldLabel>
            <Combobox
                id="source_git_credential_id"
                name="git_credential_id"
                options={options}
                value={value}
                aria-invalid={error ? true : undefined}
                aria-describedby={
                    error
                        ? 'source-git-credential-hint source-git-credential-error'
                        : 'source-git-credential-hint'
                }
                onValueChange={onChange}
            />
            <FieldDescription id="source-git-credential-hint">
                {t('brain.sources.gitCredentialHint')}
            </FieldDescription>
            <FieldError id="source-git-credential-error">{error}</FieldError>
        </Field>
    );
}

/** Repository registration and editing fields shared across the brain and Settings. */
export function SourceFormFields({
    form,
    canManageDisclosure,
    canShare,
    trustRow,
    remoteHost,
    matchingCredentials,
    canManageGitCredentials,
    onOfferCredential,
    onManageCredentials,
}: {
    form: InertiaFormProps<SourceForm>;
    canManageDisclosure: boolean;
    canShare: boolean;
    trustRow?: SourceSettingsRow | null;
    remoteHost: string;
    matchingCredentials: SourceGitCredentialOption[];
    canManageGitCredentials: boolean;
    onOfferCredential?: (host: string, remoteUrl: string) => void;
    onManageCredentials: () => void;
}) {
    const { t } = useTranslation();
    const isLocal = form.data.provider === 'local';

    const textField = (
        key: 'name' | 'remote_url' | 'local_path' | 'ref' | 'path',
        label: string,
        options: {
            isRequired?: boolean;
            hint?: string;
            placeholder?: string;
            isMono?: boolean;
        } = {},
    ) => (
        <Field data-invalid={form.errors[key] ? true : undefined}>
            <FieldLabel htmlFor={`source_${key}`}>
                {label}
                {options.isRequired ? ' *' : ''}
            </FieldLabel>
            <Input
                id={`source_${key}`}
                value={form.data[key]}
                onChange={(event) => form.setData(key, event.target.value)}
                required={options.isRequired}
                maxLength={STRING_LIMITS.NAME}
                placeholder={options.placeholder}
                className={options.isMono ? 'font-mono text-sm' : undefined}
                aria-invalid={form.errors[key] ? true : undefined}
                aria-describedby={`source-${key}-hint source-${key}-error`}
            />
            {options.hint ? (
                <FieldDescription id={`source-${key}-hint`}>
                    {options.hint}
                </FieldDescription>
            ) : null}
            <FieldError id={`source-${key}-error`}>
                {form.errors[key]}
            </FieldError>
        </Field>
    );

    const selectField = (
        key: 'provider' | 'adapter',
        label: string,
        values: readonly string[],
        labelFor: (value: string) => string,
    ) => (
        <Field data-invalid={form.errors[key] ? true : undefined}>
            <FieldLabel htmlFor={`source_${key}`}>{label} *</FieldLabel>
            <Select
                name={key}
                required
                value={form.data[key]}
                onValueChange={(value) => form.setData(key, value)}
            >
                <SelectTrigger
                    id={`source_${key}`}
                    aria-invalid={form.errors[key] ? true : undefined}
                    aria-describedby={
                        form.errors[key] ? `source-${key}-error` : undefined
                    }
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {values.map((value) => (
                        <SelectItem key={value} value={value}>
                            {labelFor(value)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldError id={`source-${key}-error`}>
                {form.errors[key]}
            </FieldError>
        </Field>
    );

    return (
        <FieldGroup className="gap-4">
            {textField('name', t('brain.sources.colName'), {
                isRequired: true,
            })}
            {trustRow ? (
                <>
                    <SourceTrustSection source={trustRow} />
                    <SourcePersonalDataSection source={trustRow} />
                </>
            ) : null}
            {selectField(
                'provider',
                t('brain.sources.colProvider'),
                PROVIDERS,
                (value) => t(`brain.sources.providers.${value}`),
            )}
            {isLocal
                ? textField('local_path', t('brain.sources.fieldLocalPath'), {
                      isRequired: true,
                      isMono: true,
                      hint: t('brain.sources.localPathHint'),
                  })
                : textField('remote_url', t('brain.sources.fieldRemoteUrl'), {
                      isRequired: true,
                      isMono: true,
                      placeholder: t('brain.sources.fieldRemoteUrlPlaceholder'),
                  })}
            {isLocal
                ? null
                : textField('ref', t('brain.sources.fieldRef'), {
                      isMono: true,
                      placeholder: t('brain.sources.fieldRefPlaceholder'),
                  })}
            {isLocal ? null : (
                <>
                    <SourceGitCredentialField
                        value={form.data.git_credential_id}
                        error={form.errors.git_credential_id}
                        credentials={matchingCredentials}
                        onChange={(credentialId) =>
                            form.setData('git_credential_id', credentialId)
                        }
                    />
                    {canManageGitCredentials &&
                    (matchingCredentials.length === 0 ||
                        form.errors.git_credential_id) &&
                    remoteHost !== '' ? (
                        <p className="text-sm text-muted-foreground">
                            {matchingCredentials.length === 0
                                ? `${t('gitCredentials.offer.fromForm')} `
                                : null}
                            {onOfferCredential ? (
                                <button
                                    type="button"
                                    className="text-primary underline underline-offset-4"
                                    onClick={() =>
                                        onOfferCredential(
                                            remoteHost,
                                            form.data.remote_url,
                                        )
                                    }
                                >
                                    {t('gitCredentials.offer.add')}
                                </button>
                            ) : (
                                <ExternalLink
                                    href={repositoriesIndex.url({
                                        query: { tab: 'connections' },
                                    })}
                                    className="text-primary underline underline-offset-4"
                                    onClick={onManageCredentials}
                                >
                                    {t(
                                        'brain.sources.manageGitCredentialsLink',
                                    )}
                                </ExternalLink>
                            )}
                        </p>
                    ) : null}
                </>
            )}
            {textField('path', t('brain.sources.fieldPath'), {
                isMono: true,
                hint: t('brain.sources.pathHint'),
            })}
            {selectField(
                'adapter',
                t('brain.sources.fieldAdapter'),
                ADAPTERS,
                (value) => t(`brain.sources.adapters.${value}`),
            )}
            {canManageDisclosure ? (
                <Field
                    data-invalid={
                        form.errors.default_visibility ? true : undefined
                    }
                >
                    <ChoiceCards
                        label={t('brain.sources.fieldVisibility')}
                        choices={visibilityChoiceCards(t)}
                        value={form.data.default_visibility}
                        onChange={(choice) =>
                            form.setData('default_visibility', choice)
                        }
                        help={visibilityFieldHelp(t)}
                        isInvalid={Boolean(form.errors.default_visibility)}
                        errorId="source-default_visibility-error"
                    />
                    <FieldError id="source-default_visibility-error">
                        {form.errors.default_visibility}
                    </FieldError>
                </Field>
            ) : null}

            <Field
                data-invalid={
                    form.errors.sync_interval_minutes ? true : undefined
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
                <FieldError>{form.errors.sync_interval_minutes}</FieldError>
            </Field>

            {canManageDisclosure && (canShare || form.data.is_shared) ? (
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
                    <FieldError>{form.errors.is_shared}</FieldError>
                </Field>
            ) : null}
        </FieldGroup>
    );
}
