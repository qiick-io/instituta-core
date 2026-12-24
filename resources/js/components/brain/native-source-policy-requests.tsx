import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import NativeSourcePolicyController from '@/actions/App/Http/Controllers/Brain/NativeSourcePolicyController';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';

export type NativeSourcePolicyRequestData = {
    id: string;
    kind: string;
    value: string | boolean;
    sourceName: string;
};

/** Changes to the native source an agent asked for. A person applies or rejects each one. */
export function NativeSourcePolicyRequests({
    requests,
    scopeId,
}: {
    requests: NativeSourcePolicyRequestData[];
    scopeId: string;
}) {
    const { t } = useTranslation();

    return (
        <section
            className="mb-4 space-y-3"
            aria-labelledby="native-source-policy-requests"
        >
            <h2 id="native-source-policy-requests" className="font-medium">
                {t('brain.proposals.publishing.requests')}
            </h2>
            <ul className="divide-y divide-border rounded-md border">
                {requests.map((request) => (
                    <PolicyRequest
                        key={request.id}
                        request={request}
                        scopeId={scopeId}
                    />
                ))}
            </ul>
        </section>
    );
}

function PolicyRequest({
    request,
    scopeId,
}: {
    request: NativeSourcePolicyRequestData;
    scopeId: string;
}) {
    const { t } = useTranslation();
    const [isConfirming, setIsConfirming] = useState(false);
    const [isDeciding, setIsDeciding] = useState(false);
    const [error, setError] = useState<string>();
    // Rules to follow ask for the source name in the confirmation, like the source settings do.
    const requiresName =
        request.kind === 'trust' && request.value === 'authoritative';
    const applyButtonId = `apply-policy-request-${request.id}`;

    const value =
        request.kind === 'sharing'
            ? t(
                  request.value
                      ? 'brain.proposals.publishing.share'
                      : 'brain.proposals.publishing.unshare',
              )
            : request.kind === 'trust'
              ? t(`brain.sources.trust.levels.${String(request.value)}`)
              : t(`brain.sources.visibilities.${String(request.value)}`);
    const title = t(`brain.proposals.publishing.requestKind.${request.kind}`, {
        value,
    });

    const decide = (accepted: boolean): void => {
        setIsDeciding(true);
        setError(undefined);
        // The server challenges the decision and the shared dialog confirms the reviewer.
        router.patch(
            NativeSourcePolicyController.url(),
            {
                policy_request_id: request.id,
                scope_id: scopeId,
                accepted,
                // The dialog only confirms after the typed name matches.
                source_name_confirmation:
                    accepted && requiresName ? request.sourceName : null,
            },
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors)[0]),
                onFinish: () => {
                    setIsDeciding(false);
                    setIsConfirming(false);
                },
            },
        );
    };

    return (
        <li className="space-y-2 p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h3 className="text-sm font-medium">{title}</h3>
                    <p className="text-sm wrap-anywhere text-muted-foreground">
                        {request.sourceName}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isDeciding}
                        aria-label={`${t('brain.proposals.publishing.rejectPolicy')}: ${title}`}
                        onClick={() => decide(false)}
                    >
                        <X aria-hidden="true" />
                        {t('brain.proposals.publishing.rejectPolicy')}
                    </Button>
                    <Button
                        id={applyButtonId}
                        type="button"
                        variant="primary-outline"
                        disabled={isDeciding}
                        aria-label={`${t('brain.proposals.publishing.applyPolicy')}: ${title}`}
                        onClick={() =>
                            requiresName ? setIsConfirming(true) : decide(true)
                        }
                    >
                        <Check aria-hidden="true" />
                        {t('brain.proposals.publishing.applyPolicy')}
                    </Button>
                </div>
            </div>
            <FieldError>{error}</FieldError>
            {requiresName ? (
                <ConfirmDestructiveDialog
                    open={isConfirming}
                    onOpenChange={(open) => {
                        if (!isDeciding) {
                            setIsConfirming(open);
                        }
                    }}
                    title={t('brain.sources.trust.confirmTitle', {
                        name: request.sourceName,
                    })}
                    description={`${title}. ${t('brain.sources.trust.meanings.authoritative')}`}
                    typedConfirmation={request.sourceName}
                    confirmLabel={t('brain.sources.trust.confirm')}
                    confirming={isDeciding}
                    returnFocusTargetSelector={`#${applyButtonId}`}
                    onConfirm={() => decide(true)}
                />
            ) : null}
        </li>
    );
}
