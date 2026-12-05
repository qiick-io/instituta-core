import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import GitCredentialsController from '@/actions/App/Http/Controllers/Settings/GitCredentialsController';
import { DatePicker } from '@/components/admin/date-picker';
import type { GitCredentialRow } from '@/pages/settings/integrations';
import { Button } from '@/components/ui/button';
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

const EMPTY_FORM: FormState = {
    name: '',
    host: 'github.com',
    kind: 'github_fine_grained',
    username: '',
    secret: '',
    expires_at: '',
};

/** Create or replace an organisation Git credential; the secret is write-only (#492). */
export function GitCredentialFormDrawer({
    editing,
    allowedHosts,
    open,
    onCancel,
    onSuccess,
}: {
    editing: GitCredentialRow | null;
    allowedHosts: string[];
    open: boolean;
    onCancel: () => void;
    onSuccess: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm<FormState>({ ...EMPTY_FORM });
    const isCreate = editing === null;
    const needsUsername = form.data.kind === 'username_token';

    useEffect(() => {
        if (!open) {
            return;
        }

        const payload: FormState = editing
            ? {
                  name: editing.name,
                  host: editing.host,
                  kind: editing.kind,
                  username: editing.username ?? '',
                  secret: '',
                  expires_at: editing.expires_at.slice(0, 10),
              }
            : {
                  ...EMPTY_FORM,
                  host: allowedHosts[0] ?? 'github.com',
              };

        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open, allowedHosts]);

    const submit = (): void => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSuccess();
            },
        };

        if (editing) {
            form.put(GitCredentialsController.update.url(editing.id), options);
        } else {
            form.post(GitCredentialsController.store.url(), options);
        }
    };

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>
                    {isCreate
                        ? t('gitCredentials.form.createTitle')
                        : t('gitCredentials.form.editTitle')}
                </DrawerTitle>
                <DrawerDescription>
                    {t('gitCredentials.form.description')}
                </DrawerDescription>
            </DrawerHeader>

            <form
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                <DrawerBody>
                    <FieldGroup className="gap-4">
                        <Field
                            data-invalid={form.errors.name ? true : undefined}
                        >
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
                                aria-invalid={
                                    form.errors.name ? true : undefined
                                }
                            />
                            <FieldError>{form.errors.name}</FieldError>
                        </Field>

                        <Field
                            data-invalid={form.errors.host ? true : undefined}
                        >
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

                        <Field
                            data-invalid={form.errors.kind ? true : undefined}
                        >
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
                            <Field
                                data-invalid={
                                    form.errors.username ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="git_credential_username">
                                    {t('gitCredentials.form.username')} *
                                </FieldLabel>
                                <Input
                                    id="git_credential_username"
                                    value={form.data.username}
                                    onChange={(event) =>
                                        form.setData(
                                            'username',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    maxLength={STRING_LIMITS.NAME}
                                />
                                <FieldError>{form.errors.username}</FieldError>
                            </Field>
                        ) : null}

                        <Field
                            data-invalid={form.errors.secret ? true : undefined}
                        >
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
                                    : t(
                                          'gitCredentials.form.secretHintReplace',
                                          {
                                              hint: editing?.secret_hint ?? '',
                                          },
                                      )}
                            </FieldDescription>
                            <FieldError>{form.errors.secret}</FieldError>
                        </Field>

                        <DatePicker
                            label={t('gitCredentials.form.expiresAt')}
                            value={form.data.expires_at || null}
                            onChange={(value) =>
                                form.setData('expires_at', value ?? '')
                            }
                            required
                            error={form.errors.expires_at}
                        />
                    </FieldGroup>
                </DrawerBody>

                <DrawerFooter>
                    <Button type="button" variant="outline" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {isCreate
                            ? t('gitCredentials.form.save')
                            : t('gitCredentials.form.update')}
                    </Button>
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
