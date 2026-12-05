import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import GitCredentialsController from '@/actions/App/Http/Controllers/Settings/GitCredentialsController';
import { GitCredentialFormFields } from '@/components/settings/git-credential-form-fields';
import type { GitCredentialRow } from '@/pages/settings/git-credentials';
import { Button } from '@/components/ui/button';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';

function csrfHeaders(): Record<string, string> {
    const cookieMatch = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    if (cookieMatch?.[1]) {
        return { 'X-XSRF-TOKEN': decodeURIComponent(cookieMatch[1]) };
    }

    const meta = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content');

    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}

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

const EMPTY_FORM: FormState = {
    name: '',
    host: 'github.com',
    kind: 'github_fine_grained',
    username: '',
    secret: '',
    expires_at: '',
};

/** Create or replace an organisation Git credential; the secret is write-only (#492, #496). */
export function GitCredentialFormDrawer({
    editing,
    allowedHosts,
    open,
    onCancel,
    onSuccess,
    initialHost,
    testRemoteUrl = '',
}: {
    editing: GitCredentialRow | null;
    allowedHosts: string[];
    open: boolean;
    onCancel: () => void;
    onSuccess: () => void;
    initialHost?: string;
    testRemoteUrl?: string;
}) {
    const { t } = useTranslation();
    const form = useForm<FormState>({ ...EMPTY_FORM });
    const [remoteUrl, setRemoteUrl] = useState(testRemoteUrl);
    const [testResult, setTestResult] = useState<TestResult | null>(null);
    const [isTesting, setIsTesting] = useState(false);
    const isCreate = editing === null;

    useEffect(() => {
        if (!open) {
            return;
        }

        const preferredHost =
            initialHost && allowedHosts.includes(initialHost)
                ? initialHost
                : (allowedHosts[0] ?? 'github.com');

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
                  host: preferredHost,
                  kind:
                      preferredHost === 'github.com'
                          ? 'github_fine_grained'
                          : 'https_token',
              };

        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        setRemoteUrl(testRemoteUrl);
        setTestResult(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open, allowedHosts, initialHost, testRemoteUrl]);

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

    const runTest = (): void => {
        if (form.data.secret.trim() === '' || remoteUrl.trim() === '') {
            setTestResult({
                status: 'auth_failed',
                message: t('gitCredentials.test.needSecretAndUrl'),
            });

            return;
        }

        setIsTesting(true);
        setTestResult(null);

        void fetch(GitCredentialsController.test.url(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...csrfHeaders(),
            },
            body: JSON.stringify({
                host: form.data.host,
                kind: form.data.kind,
                username: form.data.username || null,
                secret: form.data.secret,
                remote_url: remoteUrl.trim(),
            }),
        })
            .then(async (response) => {
                const payload = (await response.json()) as TestResult;

                if (!response.ok || typeof payload.status !== 'string') {
                    setTestResult({
                        status: 'unreachable',
                        message: t('gitCredentials.test.unreachable'),
                    });

                    return;
                }

                setTestResult({
                    status: payload.status,
                    message: payload.message ?? '',
                });
            })
            .catch(() => {
                setTestResult({
                    status: 'unreachable',
                    message: t('gitCredentials.test.unreachable'),
                });
            })
            .finally(() => setIsTesting(false));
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
                    <GitCredentialFormFields
                        form={form}
                        allowedHosts={allowedHosts}
                        isCreate={isCreate}
                        secretHint={editing?.secret_hint ?? ''}
                        remoteUrl={remoteUrl}
                        onRemoteUrlChange={setRemoteUrl}
                        testResult={testResult}
                    />
                </DrawerBody>

                <DrawerFooter className="flex flex-row flex-wrap justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={isTesting || form.processing}
                        onClick={runTest}
                    >
                        {isTesting
                            ? t('gitCredentials.test.testing')
                            : t('gitCredentials.test.button')}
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
