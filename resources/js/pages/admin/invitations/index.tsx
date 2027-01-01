import { Head, Link, usePage } from '@inertiajs/react';
import { MailPlus, Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { InvitationCreateForm } from '@/components/admin/invitation-create-form';
import {
    type InvitationRow,
    useInvitationTableColumns,
} from '@/components/admin/invitation-table-columns';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    AdjacentPageLinks,
    type AdjacentPages,
} from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import invitationsRoutes from '@/routes/invitations';
import usersRoutes from '@/routes/users';
import type { AdminRoleRef, BreadcrumbItem } from '@/types';

/**
 * Pending organisation invitations: create, resend and revoke.
 */
export default function AdminInvitationsIndex({
    organisation,
    invitations,
    roles,
    pagination,
    can,
}: {
    organisation: { id: string; name: string };
    invitations: InvitationRow[];
    roles: AdminRoleRef[];
    pagination: AdjacentPages;
    can: { create: boolean };
}) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const columns = useInvitationTableColumns(
        can.create,
        auth.user?.timezone ?? 'UTC',
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('users.title'), href: usersRoutes.index.url() },
        { title: t('invitations.title'), href: invitationsRoutes.index.url() },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <Button asChild variant="outline">
                    <Link href={usersRoutes.index.url()}>
                        <Users className="mr-1 size-4" />
                        {t('users.title')}
                    </Link>
                </Button>
            }
        >
            <Head title={t('invitations.title')} />
            <h1 className="sr-only">{t('invitations.title')}</h1>

            <PageLayout
                description={t('invitations.description')}
                footer={<AdjacentPageLinks pagination={pagination} />}
                scrollContent
            >
                <div className="space-y-8">
                    {invitations.length === 0 ? (
                        <PageEmptyState
                            icon={MailPlus}
                            title={t('invitations.empty')}
                            description={t('invitations.emptyDescription')}
                        />
                    ) : (
                        <DataTable
                            data={invitations}
                            columns={columns}
                            getRowId={(invitation) => invitation.id}
                        />
                    )}

                    {can.create ? (
                        <InvitationCreateForm
                            organisationName={organisation.name}
                            roles={roles}
                        />
                    ) : null}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
