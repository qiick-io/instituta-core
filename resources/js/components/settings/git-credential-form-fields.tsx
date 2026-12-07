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

/** Fields for create/edit plus optional connection test inputs (#492, #496). */
export function GitCredentialFormFields({
    form,
    allowedHosts,
    isCreate,
    secretHint,
    remoteUrl,
    onRemoteUrlChange,
}: {
    form: InertiaFormProps<FormState>;
    allowedHosts: string[];
    isCreate: boolean;
    secretHint: string;
    remoteUrl: string;
    onRemoteUrlChange: (value: string) => void;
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
                <Select
                    name="host"
                    required
                    value={form.data.host}
                    onValueChange={(value) => form.setData('host', value)}
                >
                    <SelectTrigger
                        id="git_credential_host"
                        aria-invalid={Boolean(form.errors.host)}
                        aria-describedby={
                            form.errors.host
                                ? 'git-credential-host-error'
                                : undefined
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
                    {form.errors.host}
                </FieldError>
            </Field>

            <GitCredentialHostGuide
                host={form.data.host}
                expiresAt={form.data.expires_at}
            />

            <Field data-invalid={form.errors.kind ? true : undefined}>
                <FieldLabel htmlFor="git_credential_kind">
                    {t('gitCredentials.form.kind')} *
                </FieldLabel>
                <Select
                    name="kind"
                    required
                    value={form.data.kind}
                    onValueChange={(value) => form.setData('kind', value)}
                >
                    <SelectTrigger
                        id="git_credential_kind"
                        aria-invalid={Boolean(form.errors.kind)}
                        aria-describedby={
                            form.errors.kind
                                ? 'git-credential-kind-error'
                                : undefined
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
                    {form.errors.kind}
                </FieldError>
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

            <Field
                data-invalid={form.errors.source_remote_url ? true : undefined}
            >
                <FieldLabel htmlFor="git_credential_test_url">
                    {t('gitCredentials.test.remoteUrl')}
                </FieldLabel>
                <Input
                    id="git_credential_test_url"
                    value={remoteUrl}
                    onChange={(event) => onRemoteUrlChange(event.target.value)}
                    placeholder="https://github.com/org/repo"
                    className="font-mono text-sm"
                    aria-invalid={
                        form.errors.source_remote_url ? true : undefined
                    }
                    aria-describedby="git-credential-test-url-hint git-credential-test-url-error"
                />
                <FieldDescription id="git-credential-test-url-hint">
                    {t('gitCredentials.test.remoteUrlHint')}
                </FieldDescription>
                <FieldError id="git-credential-test-url-error">
                    {form.errors.source_remote_url}
                </FieldError>
            </Field>
        </FieldGroup>
    );
}
