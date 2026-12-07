import { useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import GitCredentialsController from '@/actions/App/Http/Controllers/Settings/GitCredentialsController';
import { GitCredentialFormFields } from '@/components/settings/git-credential-form-fields';
import type { GitCredentialRow } from '@/pages/settings/integrations';
import { FormFooterActions } from '@/components/form-footer-actions';
import type { SourceDraft } from '@/components/brain/source-form-drawer';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { toast } from '@/lib/toast';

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
    source_remote_url?: string | null;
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

const KNOWN_TEST_FAILURE_STATUSES = new Set([
    'auth_failed',
    'wrong_scope',
    'expired',
    'not_visible',
    'unreachable',
]);

/**
 * Create or replace an organisation Git credential; the secret is write-only
 * (#492, #496). Test connection uses the footer auxiliary rule: success toast,
 * failure Alert at the top of the body (forms.md Test action results).
 */
export function GitCredentialFormDrawer({
    editing,
    allowedHosts,
    open,
    onCancel,
    onSuccess,
    initialHost,
    testRemoteUrl = '',
    canAddSource = false,
}: {
    editing: GitCredentialRow | null;
    allowedHosts: string[];
    open: boolean;
    onCancel: () => void;
    onSuccess: (sourceDraft: SourceDraft | undefined) => void;
    initialHost?: string;
    testRemoteUrl?: string;
    canAddSource?: boolean;
}) {
    const { t } = useTranslation();
    const form = useForm<FormState>({ ...EMPTY_FORM });
    const [remoteUrl, setRemoteUrl] = useState(testRemoteUrl);
    const [testFailureMessage, setTestFailureMessage] = useState<string | null>(
        null,
    );
    const [testFailureAttempt, setTestFailureAttempt] = useState(0);
    const [isTesting, setIsTesting] = useState(false);
    const [hasSuccessfulTest, setHasSuccessfulTest] = useState(false);
    const testRequest = useRef<AbortController | null>(null);
    const testFailureAlertRef = useRef<HTMLDivElement>(null);
    const sourceOfferRef = useRef<HTMLDivElement>(null);
    const isCreate = editing === null;
    const isFooterBusy = isTesting || form.processing;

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
        setTestFailureMessage(null);
        setTestFailureAttempt(0);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open, allowedHosts, initialHost, testRemoteUrl]);

    useEffect(() => {
        setHasSuccessfulTest(false);
    }, [
        open,
        remoteUrl,
        form.data.host,
        form.data.kind,
        form.data.username,
        form.data.secret,
    ]);

    useEffect(() => () => testRequest.current?.abort(), [open]);

    const canOfferSource = canAddSource && hasSuccessfulTest;
    useEffect(() => {
        if (canOfferSource) {
            sourceOfferRef.current?.scrollIntoView({ block: 'nearest' });
        }
    }, [canOfferSource]);

    useEffect(() => {
        if (testFailureMessage === null || testFailureAttempt === 0) {
            return;
        }

        testFailureAlertRef.current?.scrollIntoView({
            block: 'nearest',
            behavior: 'smooth',
        });
    }, [testFailureMessage, testFailureAttempt]);

    const showTestFailure = (message: string): void => {
        setTestFailureMessage(message);
        setTestFailureAttempt((current) => current + 1);
    };

    const failureMessageForStatus = (status: string): string => {
        if (KNOWN_TEST_FAILURE_STATUSES.has(status)) {
            return t(`gitCredentials.test.results.${status}`);
        }

        return t('gitCredentials.test.unreachable');
    };

    const submit = (shouldAddSource = false): void => {
        form.transform((payload) => ({
            ...payload,
            source_remote_url: shouldAddSource ? remoteUrl.trim() : null,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: (page: { flash: Record<string, unknown> }) => {
                form.reset();
                onSuccess(page.flash.sourceDraft as SourceDraft | undefined);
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
            showTestFailure(t('gitCredentials.test.needSecretAndUrl'));

            return;
        }

        setIsTesting(true);
        setHasSuccessfulTest(false);
        setTestFailureMessage(null);
        const request = new AbortController();
        testRequest.current = request;

        void fetch(GitCredentialsController.test.url(), {
            method: 'POST',
            signal: request.signal,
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
                    showTestFailure(t('gitCredentials.test.unreachable'));

                    return;
                }

                if (payload.status === 'ok') {
                    toast.success(
                        t('gitCredentials.test.connectionWorks', {
                            host: form.data.host,
                        }),
                    );
                    setTestFailureMessage(null);
                    setHasSuccessfulTest(true);

                    return;
                }

                showTestFailure(failureMessageForStatus(payload.status));
            })
            .catch(() => {
                if (!request.signal.aborted) {
                    showTestFailure(t('gitCredentials.test.unreachable'));
                }
            })
            .finally(() => {
                if (testRequest.current === request) {
                    testRequest.current = null;
                    setIsTesting(false);
                }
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

                    <fieldset disabled={isFooterBusy}>
                        <GitCredentialFormFields
                            form={form}
                            allowedHosts={allowedHosts}
                            isCreate={isCreate}
                            secretHint={editing?.secret_hint ?? ''}
                            remoteUrl={remoteUrl}
                            onRemoteUrlChange={setRemoteUrl}
                        />
                    </fieldset>
                    {canOfferSource ? (
                        <div ref={sourceOfferRef} className="mt-4 space-y-2">
                            <p
                                className="text-sm text-muted-foreground"
                                role="status"
                            >
                                {t('gitCredentials.test.sourceHandoffHint')}
                            </p>
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={isFooterBusy}
                                onClick={() => submit(true)}
                            >
                                {t('gitCredentials.test.addRepositorySource')}
                            </Button>
                        </div>
                    ) : null}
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
                        processingSlot={isTesting ? 'auxiliary' : 'primary'}
                        onCancel={onCancel}
                        auxiliaryAction={{
                            label: isTesting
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
