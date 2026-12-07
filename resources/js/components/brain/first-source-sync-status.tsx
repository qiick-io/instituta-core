import { Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Spinner } from '@/components/ui/spinner';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import {
    isSourceSyncActive,
    useSourceSyncPoll,
} from '@/hooks/use-source-sync-poll';
import SourceSyncController from '@/actions/App/Http/Controllers/Brain/SourceSyncController';
import { show as explorerShow } from '@/routes/explorer';
import { index as sources } from '@/routes/repositories';

export type FirstSourceSync = {
    id: string;
    name: string;
    indexed: number | null;
    total: number | null;
    itemCount: number | null;
    firstItem: string | null;
    canManage: boolean;
    reason: string | null;
    status: 'idle' | 'queued' | 'syncing' | 'restarting' | 'ok' | 'failed';
};

/** A dismissed card stays hidden and yields polling back to the Sources table. */
export function isFirstSourceSyncDismissed(sourceId: string): boolean {
    return (
        typeof window !== 'undefined' &&
        sessionStorage.getItem(dismissalKey(sourceId)) === '1'
    );
}

function dismissalKey(sourceId: string): string {
    return `instituta.source-sync.dismissed.${sourceId}`;
}

/** Polls first-sync status and refreshes the brain view once its new content is ready. */
export function FirstSourceSyncStatus({
    sync,
    contentProps,
    shouldPoll = true,
}: {
    sync: FirstSourceSync;
    contentProps: string[];
    shouldPoll?: boolean;
}) {
    const { t } = useTranslation();
    const [isDismissed, setIsDismissed] = useState(() =>
        isFirstSourceSyncDismissed(sync.id),
    );
    const [isRetrying, setIsRetrying] = useState(false);
    const wasPending = useRef(false);
    const isPending = sync.status === 'idle' || isSourceSyncActive(sync.status);
    const isSuccessful = sync.status === 'ok';
    const shouldRefresh = shouldPoll && !isDismissed;
    useSourceSyncPoll(shouldRefresh && isPending, ['firstSync', 'hasSources']);

    useEffect(() => {
        if (shouldRefresh && wasPending.current && isSuccessful) {
            router.reload({ only: contentProps });
        }
        wasPending.current = isPending;
    }, [contentProps, isPending, isSuccessful, shouldRefresh]);

    if (isDismissed) {
        return null;
    }

    const isFailed = sync.status === 'failed';
    const hasCounts = sync.indexed !== null && sync.total !== null;
    const failure =
        sync.reason === 'auth_required'
            ? 'auth'
            : sync.reason === 'quota_exceeded'
              ? 'quota'
              : 'generic';

    return (
        <Card className="mb-4 py-3">
            <CardContent className="flex flex-wrap items-center gap-3 px-4">
                <div role="status" className="min-w-0 flex-1 space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium wrap-anywhere">
                            {sync.name}
                        </span>
                        <Badge
                            variant={
                                isFailed
                                    ? 'destructive'
                                    : isSuccessful
                                      ? 'success'
                                      : 'secondary'
                            }
                        >
                            {isPending ? <Spinner aria-hidden="true" /> : null}
                            {t(`brain.sources.firstSync.${sync.status}`)}
                        </Badge>
                    </div>
                    {sync.status === 'syncing' ? (
                        <p className="text-sm text-muted-foreground">
                            {hasCounts
                                ? t('brain.sources.firstSync.indexed', {
                                      count: sync.indexed!,
                                      total: sync.total,
                                  })
                                : t('brain.sources.firstSync.reading')}
                        </p>
                    ) : null}
                    {isSuccessful && sync.itemCount !== null ? (
                        <p className="text-sm text-muted-foreground">
                            {t('brain.sources.firstSync.items', {
                                count: sync.itemCount,
                            })}
                        </p>
                    ) : null}
                    {isFailed ? (
                        <p className="text-sm text-muted-foreground">
                            {t(`brain.sources.firstSync.failure.${failure}`)}
                        </p>
                    ) : null}
                    {sync.status === 'syncing' &&
                    sync.total &&
                    sync.indexed !== null ? (
                        <Progress
                            value={(100 * sync.indexed) / sync.total}
                            aria-label={t('brain.sources.firstSync.indexing')}
                        />
                    ) : null}
                </div>
                {isSuccessful && sync.firstItem ? (
                    <Button asChild size="sm">
                        <Link href={explorerShow.url(sync.firstItem)}>
                            {t('brain.sources.firstSync.openItem')}
                        </Link>
                    </Button>
                ) : null}
                {isFailed && sync.canManage && failure === 'auth' ? (
                    <Button asChild size="sm">
                        <Link
                            href={sources.url({
                                query: { reconnect: sync.id },
                            })}
                        >
                            {t('brain.sources.firstSync.reconnect')}
                        </Link>
                    </Button>
                ) : null}
                {isFailed && sync.canManage && failure === 'generic' ? (
                    <Button
                        size="sm"
                        disabled={isRetrying}
                        onClick={() =>
                            router.post(
                                SourceSyncController.url(sync.id),
                                {},
                                {
                                    onStart: () => setIsRetrying(true),
                                    onFinish: () => setIsRetrying(false),
                                },
                            )
                        }
                    >
                        {t('brain.sources.firstSync.retry')}
                    </Button>
                ) : null}
                {!isPending ? (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            sessionStorage.setItem(dismissalKey(sync.id), '1');
                            setIsDismissed(true);
                        }}
                    >
                        {t('brain.sources.firstSync.dismiss')}
                    </Button>
                ) : null}
            </CardContent>
        </Card>
    );
}
