import type { InertiaFormProps } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { DatePicker } from '@/components/admin/date-picker';
import { GitCredentialHostGuide } from '@/components/settings/git-credential-host-guide';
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

const KINDS = ['github_fine_grained', 'https_token', 'username_token'] as const;

type FormState = {
    name: string;
    host: string;
    kind: string;
    username: string;
    secret: string;
    expires_at: string;
    source_remote_url?: string | null;
};

export type GitCredentialTestFields = {
    host: string;
    kind: string;
    username: string | null;
    secret: string | null;
    remote_url: string;
};

/** Fields for create/edit plus optional connection test inputs (#492, #496). */
export function GitCredentialFormFields({
    form,
    allowedHosts,
    isCreate,
    secretHint,
    remoteUrl,
    onRemoteUrlChange,
    testErrors,
    onClearTestError,
}: {
    form: InertiaFormProps<FormState>;
    allowedHosts: string[];
    isCreate: boolean;
    secretHint: string;
    remoteUrl: string;
    onRemoteUrlChange: (value: string) => void;
    testErrors: Partial<Record<keyof GitCredentialTestFields, string>>;
    onClearTestError: (...fields: (keyof GitCredentialTestFields)[]) => void;
}) {
    const { t } = useTranslation();
    const needsUsername = form.data.kind === 'username_token';
    const hostError = testErrors.host ?? form.errors.host;
    const kindError = testErrors.kind ?? form.errors.kind;
    const usernameError = testErrors.username ?? form.errors.username;
    const secretError = testErrors.secret ?? form.errors.secret;
    const remoteUrlError =
        testErrors.remote_url ?? form.errors.source_remote_url;

    return (
        <FieldGroup className="gap-4">
            <Field data-invalid={form.errors.name ? true : undefined}>
                <FieldLabel htmlFor="git_credential_name">
                    {t('gitCredentials.form.name')} *
                </FieldLabel>
                <Input
                    id="git_credential_name"
                    value={form.data.name}
                    onChange={(event) =>
                        form.setData('name', event.target.value)
                    }
                    required
                    maxLength={STRING_LIMITS.NAME}
                    aria-invalid={form.errors.name ? true : undefined}
                />
                <FieldError>{form.errors.name}</FieldError>
            </Field>

            <Field data-invalid={Boolean(hostError)}>
                <FieldLabel htmlFor="git_credential_host">
                    {t('gitCredentials.form.host')} *
                </FieldLabel>
                <Select
                    name="host"
                    required
                    value={form.data.host}
                    onValueChange={(value) => {
                        form.setData('host', value);
                        onClearTestError('host', 'remote_url');
                    }}
                >
                    <SelectTrigger
                        id="git_credential_host"
                        data-git-test-invalid={Boolean(testErrors.host)}
                        aria-invalid={Boolean(hostError)}
                        aria-describedby={
                            hostError ? 'git-credential-host-error' : undefined
                        }
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {allowedHosts.map((host) => (
                            <SelectItem key={host} value={host}>
                                {host}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldError id="git-credential-host-error">
                    {hostError}
                </FieldError>
            </Field>

            <GitCredentialHostGuide
                host={form.data.host}
                expiresAt={form.data.expires_at}
            />

            <Field data-invalid={Boolean(kindError)}>
                <FieldLabel htmlFor="git_credential_kind">
                    {t('gitCredentials.form.kind')} *
                </FieldLabel>
                <Select
                    name="kind"
                    required
                    value={form.data.kind}
                    onValueChange={(value) => {
                        form.setData('kind', value);
                        onClearTestError('kind', 'username');
                    }}
                >
                    <SelectTrigger
                        id="git_credential_kind"
                        data-git-test-invalid={Boolean(testErrors.kind)}
                        aria-invalid={Boolean(kindError)}
                        aria-describedby={
                            kindError ? 'git-credential-kind-error' : undefined
                        }
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {KINDS.map((kind) => (
                            <SelectItem key={kind} value={kind}>
                                {t(`gitCredentials.kinds.${kind}`)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldError id="git-credential-kind-error">
                    {kindError}
                </FieldError>
            </Field>

            {needsUsername ? (
                <Field data-invalid={Boolean(usernameError)}>
                    <FieldLabel htmlFor="git_credential_username">
                        {t('gitCredentials.form.username')} *
                    </FieldLabel>
                    <Input
                        id="git_credential_username"
                        name="username"
                        data-git-test-invalid={Boolean(testErrors.username)}
                        value={form.data.username}
                        onChange={(event) => {
                            form.setData('username', event.target.value);
                            onClearTestError('username');
                        }}
                        required
                        maxLength={STRING_LIMITS.NAME}
                        aria-invalid={Boolean(usernameError)}
                        aria-describedby={
                            usernameError
                                ? 'git_credential_username_error'
                                : undefined
                        }
                    />
                    <FieldError id="git_credential_username_error">
                        {usernameError}
                    </FieldError>
                </Field>
            ) : null}

            <Field data-invalid={Boolean(secretError)}>
                <FieldLabel htmlFor="git_credential_secret">
                    {t('gitCredentials.form.secret')}
                    {isCreate ? ' *' : ''}
                </FieldLabel>
                <Input
                    id="git_credential_secret"
                    name="secret"
                    data-git-test-invalid={Boolean(testErrors.secret)}
                    type="password"
                    autoComplete="new-password"
                    value={form.data.secret}
                    onChange={(event) => {
                        form.setData('secret', event.target.value);
                        onClearTestError('secret', 'host');
                    }}
                    required={isCreate}
                    aria-invalid={Boolean(secretError)}
                    aria-describedby={
                        secretError
                            ? 'git_credential_secret_hint git_credential_secret_error'
                            : 'git_credential_secret_hint'
                    }
                />
                <FieldDescription id="git_credential_secret_hint">
                    {isCreate
                        ? t('gitCredentials.form.secretHintCreate')
                        : t('gitCredentials.form.secretHintReplace', {
                              hint: secretHint,
                          })}
                </FieldDescription>
                <FieldError id="git_credential_secret_error">
                    {secretError}
                </FieldError>
            </Field>

            <DatePicker
                label={t('gitCredentials.form.expiresAt')}
                value={form.data.expires_at || null}
                onChange={(value) => form.setData('expires_at', value ?? '')}
                required
                error={form.errors.expires_at}
            />

            <Field data-invalid={Boolean(remoteUrlError)}>
                <FieldLabel htmlFor="git_credential_test_url">
                    {t('gitCredentials.test.remoteUrl')}
                </FieldLabel>
                <Input
                    id="git_credential_test_url"
                    name="remote_url"
                    data-git-test-invalid={Boolean(testErrors.remote_url)}
                    value={remoteUrl}
                    onChange={(event) => {
                        onRemoteUrlChange(event.target.value);
                        onClearTestError('remote_url');
                        form.clearErrors('source_remote_url');
                    }}
                    placeholder={t('gitCredentials.test.remoteUrlPlaceholder')}
                    className="font-mono text-sm"
                    aria-invalid={Boolean(remoteUrlError)}
                    aria-describedby={
                        remoteUrlError
                            ? 'git_credential_test_url_hint git_credential_test_url_error'
                            : 'git_credential_test_url_hint'
                    }
                />
                <FieldDescription id="git_credential_test_url_hint">
                    {t('gitCredentials.test.remoteUrlHint')}
                </FieldDescription>
                <FieldError id="git_credential_test_url_error">
                    {remoteUrlError}
                </FieldError>
            </Field>
        </FieldGroup>
    );
}
