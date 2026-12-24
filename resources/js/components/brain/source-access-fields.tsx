import type { RefObject } from 'react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { DatePicker } from '@/components/admin/date-picker';
import { PasswordInput } from '@/components/password-input';
import { GitCredentialHostGuide } from '@/components/settings/git-credential-host-guide';
import { Alert, AlertDescription } from '@/components/ui/alert';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import type { SourceKind } from './source-onboarding-fields';
import type { AccessFields, CheckedSource } from './add-source-drawer';

/** Presents the guarded link probe and the write-only token controls on the same step. */
export function SourceAccessFields({
    kind,
    location,
    locationField,
    isBusy,
    isLocationLocked,
    errors,
    canManageGitCredentials,
    connectionHost,
    connectionOwner,
    secret,
    username,
    expiresAt,
    checked,
    failure,
    onLocationChange,
    onPaste,
    onSecretChange,
    onUsernameChange,
    onExpiryChange,
}: {
    kind: SourceKind;
    location: string;
    locationField: RefObject<HTMLInputElement | null>;
    isBusy: boolean;
    isLocationLocked: boolean;
    errors: Partial<Record<keyof AccessFields, string>>;
    canManageGitCredentials: boolean;
    connectionHost: string | null;
    connectionOwner: string | null;
    secret: string;
    username: string;
    expiresAt: string | null;
    checked: CheckedSource | null;
    failure: string | null;
    onLocationChange: (location: string) => void;
    onPaste: (location: string) => void;
    onSecretChange: (secret: string) => void;
    onUsernameChange: (username: string) => void;
    onExpiryChange: (date: string | null) => void;
}) {
    const { t } = useTranslation();
    const isLocal = kind === 'local';
    const locationId = useId();
    const secretId = useId();
    const usernameId = useId();
    const locationError = errors[isLocal ? 'local_path' : 'remote_url'];

    return (
        <>
            <section className="grid gap-4">
                <div className="grid gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('brain.sources.wizard.sections.source')}
                    </h3>
                    <Separator />
                </div>
                <Field data-invalid={Boolean(locationError)}>
                    <FieldLabel htmlFor={locationId}>
                        {t(
                            isLocal
                                ? 'brain.sources.wizard.localPath'
                                : 'brain.sources.wizard.repositoryLink',
                        )}
                    </FieldLabel>
                    <Input
                        ref={locationField}
                        id={locationId}
                        name={isLocal ? 'local_path' : 'remote_url'}
                        value={location}
                        autoComplete="off"
                        disabled={isBusy}
                        readOnly={isLocationLocked}
                        required
                        aria-invalid={Boolean(locationError)}
                        aria-describedby={
                            locationError
                                ? `${locationId}-error ${locationId}-help`
                                : `${locationId}-help`
                        }
                        onChange={(event) =>
                            onLocationChange(event.target.value)
                        }
                        onPaste={
                            isLocal || isLocationLocked
                                ? undefined
                                : (event) => {
                                      const pasted = event.clipboardData
                                          .getData('text')
                                          .trim();
                                      if (pasted === '') {
                                          return;
                                      }
                                      event.preventDefault();
                                      onPaste(pasted);
                                  }
                        }
                    />
                    <FieldDescription id={`${locationId}-help`}>
                        {t(
                            isLocal
                                ? 'brain.sources.wizard.localHelp'
                                : 'brain.sources.wizard.linkHelp',
                        )}
                    </FieldDescription>
                    <FieldError id={`${locationId}-error`}>
                        {locationError}
                    </FieldError>
                </Field>
            </section>
            {connectionHost ? (
                <section className="grid gap-4">
                    <div className="grid gap-2">
                        <h3 className="text-sm font-semibold">
                            {t('brain.sources.wizard.sections.access')}
                        </h3>
                        <Separator />
                    </div>
                    <div className="grid gap-3 rounded-md border p-3">
                        <p role="status" className="text-sm">
                            {t(
                                canManageGitCredentials
                                    ? 'brain.sources.wizard.privateHelp'
                                    : 'brain.sources.wizard.connectionPermission',
                            )}
                        </p>
                        {canManageGitCredentials ? (
                            <>
                                <GitCredentialHostGuide
                                    isOnboarding
                                    host={connectionHost}
                                    expiresAt={expiresAt ?? ''}
                                    owner={connectionOwner ?? undefined}
                                />
                                {kind === 'git' ? (
                                    <Field
                                        data-invalid={
                                            errors.username ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor={usernameId}>
                                            {t('brain.sources.wizard.username')}
                                        </FieldLabel>
                                        <Input
                                            id={usernameId}
                                            aria-invalid={Boolean(
                                                errors.username,
                                            )}
                                            aria-describedby={
                                                errors.username
                                                    ? `${usernameId}-error`
                                                    : undefined
                                            }
                                            value={username}
                                            onChange={(event) =>
                                                onUsernameChange(
                                                    event.target.value,
                                                )
                                            }
                                            autoComplete="off"
                                        />
                                        <FieldError id={`${usernameId}-error`}>
                                            {errors.username}
                                        </FieldError>
                                    </Field>
                                ) : null}
                                <Field
                                    data-invalid={
                                        errors.secret ? true : undefined
                                    }
                                >
                                    <FieldLabel htmlFor={secretId}>
                                        {t('brain.sources.wizard.token')}
                                    </FieldLabel>
                                    <PasswordInput
                                        id={secretId}
                                        aria-invalid={Boolean(errors.secret)}
                                        aria-describedby={
                                            errors.secret
                                                ? `${secretId}-error`
                                                : undefined
                                        }
                                        name="secret"
                                        value={secret}
                                        disabled={isBusy}
                                        onChange={(event) =>
                                            onSecretChange(event.target.value)
                                        }
                                        autoComplete="off"
                                        required
                                        minLength={8}
                                    />
                                    <FieldError id={`${secretId}-error`}>
                                        {errors.secret}
                                    </FieldError>
                                </Field>
                                {expiresAt !== null ? (
                                    <DatePicker
                                        label={t(
                                            'brain.sources.wizard.expiration',
                                        )}
                                        value={expiresAt}
                                        onChange={onExpiryChange}
                                        error={errors.expires_at}
                                        required
                                    />
                                ) : null}
                            </>
                        ) : null}
                    </div>
                </section>
            ) : null}
            {checked ? (
                <Alert role="status">
                    <AlertDescription>
                        {t(
                            checked.connection
                                ? 'brain.sources.wizard.checkedConnection'
                                : 'brain.sources.wizard.checked',
                            {
                                name: checked.name,
                                connection: checked.connection?.name,
                            },
                        )}
                        {checked.ref ? (
                            <span>
                                {t('brain.sources.wizard.defaultBranch', {
                                    branch: checked.ref,
                                })}
                            </span>
                        ) : null}
                    </AlertDescription>
                </Alert>
            ) : null}
            {failure ? (
                <Alert variant="destructive">
                    <AlertDescription>
                        {t(
                            failure === 'check_again' ||
                                failure === 'unavailable'
                                ? `brain.sources.wizard.${failure}`
                                : `gitCredentials.test.results.${failure}`,
                        )}
                    </AlertDescription>
                </Alert>
            ) : null}
        </>
    );
}
