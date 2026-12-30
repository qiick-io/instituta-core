import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { appLocale } from '@/lib/format';
import { toast } from '@/lib/toast';
import { index as apiKeys } from '@/routes/api-keys';
import { index as connectedApps } from '@/routes/mcp-oauth/connected-apps';
import { cancel } from '@/routes/review/decisions';

export type DecisionSetHead = {
    id: string;
    /** The four characters the notification also shows, so a person can tell two lists apart. */
    reference: string;
    is_prepared_in_browser: boolean;
    state:
        | 'preparing'
        | 'waiting'
        | 'queued'
        | 'processing'
        | 'confirmed'
        | 'expired'
        | 'stale'
        | 'cancelled';
    scope: string | null;
    reviewer_name: string;
    key_name: string | null;
    /** Null when nothing active prepared the list. */
    revoke_in: 'api_keys' | 'connected_apps' | null;
    expires_at: string;
};

/** What a decision list is, and the way to stop one the person did not ask for. */
export function DecisionSetFacts({
    decisionSet,
    isBusy,
    children,
}: {
    decisionSet: DecisionSetHead;
    isBusy: boolean;
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const [isCancelling, setIsCancelling] = useState(false);
    const isWaiting = decisionSet.state === 'waiting';
    const canCancel =
        !decisionSet.is_prepared_in_browser &&
        (isWaiting || decisionSet.state === 'preparing');
    const expiryTime = new Intl.DateTimeFormat(appLocale(), {
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(decisionSet.expires_at));

    return (
        <Card className="gap-4 py-4">
            <CardHeader className="items-center px-4">
                <CardTitle>
                    <h2>{t('review.decisions.setSummary')}</h2>
                </CardTitle>
                {canCancel ? (
                    <CardAction>
                        <Button
                            type="button"
                            variant="destructive-outline"
                            disabled={isBusy || isCancelling}
                            onClick={() =>
                                router.post(
                                    cancel.url(decisionSet.id),
                                    {},
                                    {
                                        onStart: () => setIsCancelling(true),
                                        onFinish: () => setIsCancelling(false),
                                        onError: () =>
                                            toast.error(
                                                t(
                                                    'review.decisions.cancel.failed',
                                                ),
                                            ),
                                    },
                                )
                            }
                        >
                            {t('review.decisions.cancel.action')}
                        </Button>
                    </CardAction>
                ) : null}
            </CardHeader>
            <CardContent className="grid gap-4 px-4">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-muted-foreground">
                    <Badge variant="secondary">
                        {t(`review.decisions.state.${decisionSet.state}`)}
                    </Badge>
                    <span className="text-foreground">
                        {t('review.decisions.reference', {
                            reference: decisionSet.reference,
                        })}
                    </span>
                    <span>
                        {t('review.decisions.reviewer', {
                            name: decisionSet.reviewer_name,
                        })}
                    </span>
                    {decisionSet.scope ? (
                        <span>{decisionSet.scope}</span>
                    ) : null}
                    {decisionSet.key_name ? (
                        <span>
                            {t('review.decisions.preparedWith', {
                                key: decisionSet.key_name,
                            })}
                        </span>
                    ) : null}
                    {isWaiting ? (
                        <span>
                            {t('review.decisions.expiresAt', {
                                time: expiryTime,
                            })}
                        </span>
                    ) : null}
                </div>
                {children}
            </CardContent>
        </Card>
    );
}

/** After stopping a list: the page where the person can end the access of what prepared it. */
export function RevokePreparer({
    revokeIn,
}: {
    revokeIn: DecisionSetHead['revoke_in'];
}) {
    const { t } = useTranslation();

    if (revokeIn === null) {
        return null;
    }

    return (
        <p>
            {t(`review.decisions.cancel.${revokeIn}`)}{' '}
            <Link
                href={
                    revokeIn === 'api_keys'
                        ? apiKeys.url()
                        : connectedApps.url()
                }
                className="underline underline-offset-4"
            >
                {t(`review.decisions.cancel.${revokeIn}Action`)}
            </Link>
        </p>
    );
}
