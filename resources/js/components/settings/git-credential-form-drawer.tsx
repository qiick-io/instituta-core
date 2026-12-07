import { useForm, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import GitCredentialsController from '@/actions/App/Http/Controllers/Settings/GitCredentialsController';
import {
    GitCredentialFormFields,
    type GitCredentialTestFields,
} from '@/components/settings/git-credential-form-fields';
import type { GitCredentialRow } from '@/pages/settings/integrations';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { toast } from '@/lib/toast';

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
};

const TEST_FIELD_ORDER = [
    'remote_url',
    'host',
    'kind',
    'username',
    'secret',
] as const satisfies readonly (keyof GitCredentialTestFields)[];

const EMPTY_FORM: FormState = {
    name: '',
    host: 'github.com',
    kind: 'github_fine_grained',
    username: '',
    secret: '',
    expires_at: '',
};

const KNOWN_TEST_FAILURE_STATUSES = new Set([
    'auth_failed',
    'wrong_scope',
    'expired',
    'not_visible',
    'unreachable',
]);

/**
 * Create or replace a write-only Git credential. The auxiliary probe owns
 * its validation errors so a test URL never blocks saving.
 */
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
    const test = useHttp<GitCredentialTestFields, TestResult>();
    const [remoteUrl, setRemoteUrl] = useState(testRemoteUrl);
    const [testFailureMessage, setTestFailureMessage] = useState<string | null>(
        null,
    );
    const [testFailureAttempt, setTestFailureAttempt] = useState(0);
    const [fieldToFocus, setFieldToFocus] =
        useState<keyof GitCredentialTestFields>();
    const formRef = useRef<HTMLFormElement>(null);
    const testFailureAlertRef = useRef<HTMLDivElement>(null);
    const isCreate = editing === null;
    const isFooterBusy = test.processing || form.processing;

    useEffect(() => {
        test.cancel();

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
        test.clearErrors();
        setFieldToFocus(undefined);
        setRemoteUrl(testRemoteUrl);
        setTestFailureMessage(null);
        setTestFailureAttempt(0);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open, allowedHosts, initialHost, testRemoteUrl]);

    useEffect(() => {
        if (fieldToFocus !== undefined) {
            formRef.current
                ?.querySelector<HTMLElement>(
                    `[data-git-test-field="${fieldToFocus}"]`,
                )
                ?.focus();
            setFieldToFocus(undefined);
        }
    }, [fieldToFocus]);

    useEffect(() => {
        if (testFailureMessage === null || testFailureAttempt === 0) {
            return;
        }

        testFailureAlertRef.current?.scrollIntoView({
            block: 'nearest',
        });
    }, [testFailureMessage, testFailureAttempt]);

    const submit = (): void => {
        if (isFooterBusy) {
            return;
        }

        test.clearErrors();
        setTestFailureMessage(null);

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
        test.clearErrors();
        setTestFailureMessage(null);

        test.transform(() => ({
            host: form.data.host,
            kind: form.data.kind,
            username: form.data.username || null,
            secret: form.data.secret || null,
            remote_url: remoteUrl.trim(),
        }));

        const showRequestFailure = (): void => {
            toast.error(t('gitCredentials.test.unreachable'));
        };

        void test
            .submit(GitCredentialsController.test(editing?.id), {
                onSuccess: (result) => {
                    if (result?.status === 'ok') {
                        toast.success(
                            t('gitCredentials.test.connectionWorks', {
                                host: form.data.host,
                            }),
                        );
                    } else if (
                        KNOWN_TEST_FAILURE_STATUSES.has(result?.status)
                    ) {
                        setTestFailureMessage(
                            t(`gitCredentials.test.results.${result.status}`),
                        );
                        setTestFailureAttempt((current) => current + 1);
                    } else {
                        showRequestFailure();
                    }
                },
                onError: (errors) => {
                    setFieldToFocus(
                        TEST_FIELD_ORDER.find((field) => errors[field]),
                    );
                },
                onHttpException: showRequestFailure,
                onNetworkError: showRequestFailure,
            })
            .catch(() => {
                // Inertia has already routed the failure or cancelled the probe.
            });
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
                ref={formRef}
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                <DrawerBody>
                    {testFailureMessage ? (
                        <div
                            key={testFailureAttempt}
                            ref={testFailureAlertRef}
                            className="mb-4"
                        >
                            <Alert
                                variant="destructive"
                                data-test="git-credential-test-failure"
                            >
                                <AlertTitle>
                                    {t('gitCredentials.test.failureTitle')}
                                </AlertTitle>
                                <AlertDescription>
                                    {testFailureMessage}
                                </AlertDescription>
                            </Alert>
                        </div>
                    ) : null}

                    <GitCredentialFormFields
                        form={form}
                        allowedHosts={allowedHosts}
                        isCreate={isCreate}
                        secretHint={editing?.secret_hint ?? ''}
                        remoteUrl={remoteUrl}
                        onRemoteUrlChange={setRemoteUrl}
                        testErrors={test.errors}
                        onClearTestError={test.clearErrors}
                    />
                </DrawerBody>

                <DrawerFooter>
                    <FormFooterActions
                        primaryLabel={
                            isCreate
                                ? t('gitCredentials.form.save')
                                : t('gitCredentials.form.update')
                        }
                        primaryType="submit"
                        isProcessing={isFooterBusy}
                        processingSlot={
                            test.processing ? 'auxiliary' : 'primary'
                        }
                        onCancel={onCancel}
                        auxiliaryAction={{
                            label: test.processing
                                ? t('gitCredentials.test.testing')
                                : t('gitCredentials.test.button'),
                            onClick: runTest,
                            'data-test': 'git-credential-test',
                        }}
                    />
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
