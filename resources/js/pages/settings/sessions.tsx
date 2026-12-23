import { Head, router, usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { LogOut, Monitor } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatRelativeTime } from '@/lib/relative-time';
import {
    destroy,
    destroyOthers,
    index as sessionsIndex,
} from '@/routes/sessions';
import type { BrowserSession } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';

/**
 * Settings → Sessions: every browser signed in to this account, with sign-out per
 * browser and for all other browsers. The shared table keeps the browser and
 * sign-out action visible on narrow screens.
 */
export default function Sessions({ sessions }: { sessions: BrowserSession[] }) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.sessions');
    const layoutProps = {
        breadcrumbs: [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title,
                href: sessionsIndex(),
            },
        ],
        wide: true,
    };
    const { locale } = usePage().props;
    const [sessionToRevoke, setSessionToRevoke] =
        useState<BrowserSession | null>(null);
    const [isRevokingOthers, setIsRevokingOthers] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);

    const hasOtherSessions = sessions.some(
        (session) => !session.isCurrentDevice,
    );

    const confirmRevoke = () => {
        setIsConfirming(true);

        const visit = sessionToRevoke
            ? destroy(sessionToRevoke.publicId)
            : destroyOthers();

        // Close this dialog first: the server may ask to confirm identity in the shared dialog.
        setSessionToRevoke(null);
        setIsRevokingOthers(false);
        router.visit(visit, {
            preserveScroll: true,
            onFinish: () => setIsConfirming(false),
        });
    };

    const columns: ColumnDef<BrowserSession>[] = [
        {
            id: 'name',
            header: t('settings.sessions.columns.browser'),
            cell: ({ row }) => {
                const session = row.original;

                return (
                    <div className="flex items-center gap-2">
                        <Monitor
                            className="size-4 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                        <TruncatedText
                            className="font-medium"
                            text={t('settings.sessions.browserOnPlatform', {
                                browser: session.browser,
                                platform: session.platform,
                            })}
                        />
                        {session.isCurrentDevice ? (
                            <Badge variant="success">
                                {t('settings.sessions.thisDevice')}
                            </Badge>
                        ) : null}
                    </div>
                );
            },
        },
        {
            id: 'ip_address',
            header: t('settings.sessions.columns.ipAddress'),
            meta: { cellClassName: 'font-mono text-xs text-muted-foreground' },
            cell: ({ row }) => row.original.ipAddress ?? '—',
        },
        {
            id: 'last_active_at',
            header: t('settings.sessions.columns.lastActive'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) =>
                formatRelativeTime(row.original.lastActiveAt, locale),
        },
        {
            id: 'actions',
            size: 40,
            header: () => (
                <span className="sr-only">{t('common.actions')}</span>
            ),
            meta: { headerClassName: 'w-10', cellClassName: 'text-right' },
            cell: ({ row }) =>
                row.original.isCurrentDevice ? null : (
                    <DataTableRowActions label={t('common.actions')}>
                        <HeaderIconButton
                            variant="ghost"
                            size="icon-sm"
                            label={t('settings.sessions.signOut')}
                            onClick={() => setSessionToRevoke(row.original)}
                        >
                            <LogOut />
                        </HeaderIconButton>
                    </DataTableRowActions>
                ),
        },
    ];

    return (
        <AppLayout {...layoutProps}>
            <SettingsLayout>
                <Head title={title} />

                <h1 className="sr-only">{title}</h1>

                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.sessions.description')}
                    />

                    {sessions.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={Monitor}
                            title={t('settings.sessions.emptyTitle')}
                            description={t(
                                'settings.sessions.emptyDescription',
                            )}
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={sessions}
                            getRowId={(session) => session.publicId}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}

                    {hasOtherSessions ? (
                        <div className="flex justify-end">
                            <Button
                                variant="destructive-outline"
                                onClick={() => setIsRevokingOthers(true)}
                                data-test="sign-out-other-sessions"
                            >
                                <LogOut />
                                {t('settings.sessions.signOutOthers')}
                            </Button>
                        </div>
                    ) : null}
                </div>

                <ConfirmDestructiveDialog
                    open={sessionToRevoke !== null || isRevokingOthers}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setSessionToRevoke(null);
                            setIsRevokingOthers(false);
                        }
                    }}
                    title={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersTitle')
                            : t('settings.sessions.confirm.title')
                    }
                    description={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersDescription')
                            : t('settings.sessions.confirm.description')
                    }
                    confirmLabel={t('settings.sessions.signOut')}
                    confirming={isConfirming}
                    onConfirm={confirmRevoke}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
