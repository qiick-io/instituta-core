import { useForm } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import GitCredentialsController from "@/actions/App/Http/Controllers/Settings/GitCredentialsController";
import { GitCredentialFormFields } from "@/components/settings/git-credential-form-fields";
import type { GitCredentialRow } from "@/pages/settings/integrations";
import { FormFooterActions } from "@/components/form-footer-actions";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import {
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from "@/components/ui/drawer";
import { Spinner } from "@/components/ui/spinner";
import { toast } from "@/lib/toast";

function csrfHeaders(): Record<string, string> {
    const cookieMatch = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    if (cookieMatch?.[1]) {
        return { "X-XSRF-TOKEN": decodeURIComponent(cookieMatch[1]) };
    }

    const meta = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute("content");

    return meta ? { "X-CSRF-TOKEN": meta } : {};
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
    name: "",
    host: "github.com",
    kind: "github_fine_grained",
    username: "",
    secret: "",
    expires_at: "",
};

const KNOWN_TEST_FAILURE_STATUSES = new Set([
    "auth_failed",
    "wrong_scope",
    "expired",
    "not_visible",
    "unreachable",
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
    testRemoteUrl = "",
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
    const [testFailureMessage, setTestFailureMessage] = useState<string | null>(
        null,
    );
    const [isTesting, setIsTesting] = useState(false);
    const testFailureAlertRef = useRef<HTMLDivElement>(null);
    const isCreate = editing === null;
    const isFooterBusy = isTesting || form.processing;

    useEffect(() => {
        if (!open) {
            return;
        }

        const preferredHost =
            initialHost && allowedHosts.includes(initialHost)
                ? initialHost
                : (allowedHosts[0] ?? "github.com");

        const payload: FormState = editing
            ? {
                  name: editing.name,
                  host: editing.host,
                  kind: editing.kind,
                  username: editing.username ?? "",
                  secret: "",
                  expires_at: editing.expires_at.slice(0, 10),
              }
            : {
                  ...EMPTY_FORM,
                  host: preferredHost,
                  kind:
                      preferredHost === "github.com"
                          ? "github_fine_grained"
                          : "https_token",
              };

        form.setDefaults({ ...payload });
        form.setData(payload);
        form.clearErrors();
        setRemoteUrl(testRemoteUrl);
        setTestFailureMessage(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [editing, open, allowedHosts, initialHost, testRemoteUrl]);

    const showTestFailure = (message: string): void => {
        setTestFailureMessage(message);

        queueMicrotask(() => {
            testFailureAlertRef.current?.scrollIntoView({
                block: "nearest",
                behavior: "smooth",
            });
        });
    };

    const failureMessageForStatus = (status: string): string => {
        if (KNOWN_TEST_FAILURE_STATUSES.has(status)) {
            return t(`gitCredentials.test.results.${status}`);
        }

        return t("gitCredentials.test.unreachable");
    };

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
        if (form.data.secret.trim() === "" || remoteUrl.trim() === "") {
            showTestFailure(t("gitCredentials.test.needSecretAndUrl"));

            return;
        }

        setIsTesting(true);
        setTestFailureMessage(null);

        void fetch(GitCredentialsController.test.url(), {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-Requested-With": "XMLHttpRequest",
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

                if (!response.ok || typeof payload.status !== "string") {
                    showTestFailure(t("gitCredentials.test.unreachable"));

                    return;
                }

                if (payload.status === "ok") {
                    toast.success(
                        t("gitCredentials.test.connectionWorks", {
                            host: form.data.host,
                        }),
                    );
                    setTestFailureMessage(null);

                    return;
                }

                showTestFailure(failureMessageForStatus(payload.status));
            })
            .catch(() => {
                showTestFailure(t("gitCredentials.test.unreachable"));
            })
            .finally(() => setIsTesting(false));
    };

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>
                    {isCreate
                        ? t("gitCredentials.form.createTitle")
                        : t("gitCredentials.form.editTitle")}
                </DrawerTitle>
                <DrawerDescription>
                    {t("gitCredentials.form.description")}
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
                        <div ref={testFailureAlertRef} className="mb-4">
                            <Alert
                                variant="destructive"
                                data-test="git-credential-test-failure"
                            >
                                <AlertTitle>
                                    {t("gitCredentials.test.failureTitle")}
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
                        secretHint={editing?.secret_hint ?? ""}
                        remoteUrl={remoteUrl}
                        onRemoteUrlChange={setRemoteUrl}
                    />
                </DrawerBody>

                <DrawerFooter>
                    <FormFooterActions
                        primaryLabel={
                            isCreate
                                ? t("gitCredentials.form.save")
                                : t("gitCredentials.form.update")
                        }
                        primaryType="submit"
                        isProcessing={isFooterBusy}
                        processingSlot={isTesting ? "auxiliary" : "primary"}
                        onCancel={onCancel}
                        auxiliary={
                            <Button
                                type="button"
                                variant="secondary"
                                className="w-full sm:w-auto"
                                disabled={isFooterBusy}
                                aria-busy={isTesting || undefined}
                                onClick={runTest}
                                data-test="git-credential-test"
                            >
                                {isTesting ? <Spinner /> : null}
                                {isTesting
                                    ? t("gitCredentials.test.testing")
                                    : t("gitCredentials.test.button")}
                            </Button>
                        }
                    />
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
