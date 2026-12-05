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
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';
import { STRING_LIMITS } from '@/lib/string-limits';

const KINDS = ['github_fine_grained', 'https_token', 'username_token'] as const;

type FormState = {
    name: string;
    host: string;
    kind: string;
    username: string;
    secret: string;
    expires_at: string;
};

type TestResult = {
    status: string;
    message: string;
};

/** Fields for create/edit plus optional connection test inputs (#492, #496). */
export function GitCredentialFormFields({
    form,
    allowedHosts,
    isCreate,
    secretHint,
    remoteUrl,
    onRemoteUrlChange,
    testResult,
}: {
    form: InertiaFormProps<FormState>;
    allowedHosts: string[];
    isCreate: boolean;
    secretHint: string;
    remoteUrl: string;
    onRemoteUrlChange: (value: string) => void;
    testResult: TestResult | null;
}) {
    const { t } = useTranslation();
    const needsUsername = form.data.kind === 'username_token';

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

            <Field data-invalid={form.errors.host ? true : undefined}>
                <FieldLabel htmlFor="git_credential_host">
                    {t('gitCredentials.form.host')} *
                </FieldLabel>
                <NativeSelect
                    id="git_credential_host"
                    value={form.data.host}
                    onChange={(event) =>
                        form.setData('host', event.target.value)
                    }
                >
                    {allowedHosts.map((host) => (
                        <NativeSelectOption key={host} value={host}>
                            {host}
                        </NativeSelectOption>
                    ))}
                </NativeSelect>
                <FieldError>{form.errors.host}</FieldError>
            </Field>

            <GitCredentialHostGuide
                host={form.data.host}
                expiresAt={form.data.expires_at}
            />

            <Field data-invalid={form.errors.kind ? true : undefined}>
                <FieldLabel htmlFor="git_credential_kind">
                    {t('gitCredentials.form.kind')} *
                </FieldLabel>
                <NativeSelect
                    id="git_credential_kind"
                    value={form.data.kind}
                    onChange={(event) =>
                        form.setData('kind', event.target.value)
                    }
                >
                    {KINDS.map((kind) => (
                        <NativeSelectOption key={kind} value={kind}>
                            {t(`gitCredentials.kinds.${kind}`)}
                        </NativeSelectOption>
                    ))}
                </NativeSelect>
                <FieldError>{form.errors.kind}</FieldError>
            </Field>

            {needsUsername ? (
                <Field data-invalid={form.errors.username ? true : undefined}>
                    <FieldLabel htmlFor="git_credential_username">
                        {t('gitCredentials.form.username')} *
                    </FieldLabel>
                    <Input
                        id="git_credential_username"
                        value={form.data.username}
                        onChange={(event) =>
                            form.setData('username', event.target.value)
                        }
                        required
                        maxLength={STRING_LIMITS.NAME}
                    />
                    <FieldError>{form.errors.username}</FieldError>
                </Field>
            ) : null}

            <Field data-invalid={form.errors.secret ? true : undefined}>
                <FieldLabel htmlFor="git_credential_secret">
                    {t('gitCredentials.form.secret')}
                    {isCreate ? ' *' : ''}
                </FieldLabel>
                <Input
                    id="git_credential_secret"
                    type="password"
                    autoComplete="new-password"
                    value={form.data.secret}
                    onChange={(event) =>
                        form.setData('secret', event.target.value)
                    }
                    required={isCreate}
                />
                <FieldDescription>
                    {isCreate
                        ? t('gitCredentials.form.secretHintCreate')
                        : t('gitCredentials.form.secretHintReplace', {
                              hint: secretHint,
                          })}
                </FieldDescription>
                <FieldError>{form.errors.secret}</FieldError>
            </Field>

            <DatePicker
                label={t('gitCredentials.form.expiresAt')}
                value={form.data.expires_at || null}
                onChange={(value) => form.setData('expires_at', value ?? '')}
                required
                error={form.errors.expires_at}
            />

            <Field>
                <FieldLabel htmlFor="git_credential_test_url">
                    {t('gitCredentials.test.remoteUrl')}
                </FieldLabel>
                <Input
                    id="git_credential_test_url"
                    value={remoteUrl}
                    onChange={(event) => onRemoteUrlChange(event.target.value)}
                    placeholder="https://github.com/org/repo"
                    className="font-mono text-sm"
                />
                <FieldDescription>
                    {t('gitCredentials.test.remoteUrlHint')}
                </FieldDescription>
            </Field>

            {testResult ? (
                <p
                    className={
                        testResult.status === 'ok'
                            ? 'text-sm text-muted-foreground'
                            : 'text-sm text-destructive'
                    }
                    role="status"
                    data-test-status={testResult.status}
                >
                    {t(`gitCredentials.test.results.${testResult.status}`, {
                        defaultValue: testResult.message,
                    })}
                </p>
            ) : null}
        </FieldGroup>
    );
}
