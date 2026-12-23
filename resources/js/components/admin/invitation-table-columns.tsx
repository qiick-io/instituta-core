import type { ColumnDef } from '@tanstack/react-table';
import { router } from '@inertiajs/react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';
import invitationsRoutes from '@/routes/invitations';

export type InvitationRow = {
    id: string;
    email: string;
    roles: string[];
    company_name: string | null;
    product_name: string | null;
    expires_at: string;
    is_expired: boolean;
};

/**
 * Column definitions for the pending invitations data table.
 */
export function useInvitationTableColumns(
    canCreate: boolean,
    timeZone: string,
): ColumnDef<InvitationRow>[] {
    const { t, i18n } = useTranslation();

    return useMemo(
        () => [
            {
                id: 'email',
                header: t('invitations.email'),
                cell: ({ row }) => row.original.email,
            },
            {
                id: 'roles',
                header: t('invitations.roles'),
                cell: ({ row }) => (
                    <div className="flex flex-wrap gap-1">
                        {row.original.roles.map((role) => (
                            <Badge key={role} variant="secondary">
                                {role}
                            </Badge>
                        ))}
                    </div>
                ),
            },
            {
                id: 'scope',
                header: t('invitations.scope'),
                cell: ({ row }) =>
                    row.original.product_name ??
                    row.original.company_name ??
                    t('invitations.organisationWide'),
            },
            {
                id: 'expires',
                header: t('invitations.expires'),
                cell: ({ row }) =>
                    row.original.is_expired
                        ? t('invitations.expired')
                        : formatDateTime(
                              row.original.expires_at,
                              { dateStyle: 'medium', timeStyle: 'short' },
                              i18n.language,
                              timeZone,
                          ),
            },
            ...(canCreate
                ? [
                      {
                          id: 'actions',
                          header: t('invitations.actions'),
                          meta: {
                              headerClassName: 'w-[1%] text-right',
                              cellClassName: 'text-right',
                              isRowClickIgnored: true,
                          },
                          cell: ({
                              row: { original: invitation },
                          }: {
                              row: { original: InvitationRow };
                          }) => (
                              <div className="flex justify-end gap-2">
                                  <Button
                                      type="button"
                                      size="sm"
                                      variant="outline"
                                      onClick={() => {
                                          router.put(
                                              invitationsRoutes.update.url(
                                                  invitation.id,
                                              ),
                                          );
                                      }}
                                  >
                                      {t('invitations.resend')}
                                  </Button>
                                  <Button
                                      type="button"
                                      size="sm"
                                      variant="destructive"
                                      onClick={() => {
                                          router.delete(
                                              invitationsRoutes.destroy.url(
                                                  invitation.id,
                                              ),
                                          );
                                      }}
                                  >
                                      {t('invitations.revoke')}
                                  </Button>
                              </div>
                          ),
                      } satisfies ColumnDef<InvitationRow>,
                  ]
                : []),
        ],
        [canCreate, i18n.language, t, timeZone],
    );
}
