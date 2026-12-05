import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, Link, router } from '@inertiajs/react';
import { MailPlus, Users } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import invitationsRoutes from '@/routes/invitations';
import usersRoutes from '@/routes/users';
import type { AdminRoleRef, BreadcrumbItem } from '@/types';

type InvitationRow = {
    id: string;
    email: string;
    roles: string[];
    company_name: string | null;
    product_name: string | null;
    expires_at: string;
    is_expired: boolean;
};

type ScopeOption = { id: string; name: string; company_id?: string };

/**
 * Pending organisation invitations: create, resend and revoke.
 */
export default function AdminInvitationsIndex({
    organisation,
    invitations,
    roles,
    companies,
    products,
    can,
}: {
    organisation: { id: string; name: string };
    invitations: InvitationRow[];
    roles: AdminRoleRef[];
    companies: ScopeOption[];
    products: ScopeOption[];
    can: { create: boolean };
}) {
    const { t } = useTranslation();
    const [selectedRoles, setSelectedRoles] = useState<string[]>(
        roles[0] ? [roles[0].name] : [],
    );
    const [scopeKind, setScopeKind] = useState<
        'organisation' | 'company' | 'product'
    >('organisation');
    const [companyId, setCompanyId] = useState<string>('');
    const [productId, setProductId] = useState<string>('');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('users.title'), href: usersRoutes.index.url() },
        { title: t('invitations.title'), href: invitationsRoutes.index.url() },
    ];

    const toggleRole = (roleName: string, isChecked: boolean): void => {
        setSelectedRoles((current) => {
            if (isChecked) {
                return current.includes(roleName)
                    ? current
                    : [...current, roleName];
            }

            return current.filter((entry) => entry !== roleName);
        });
    };

    const columns: ColumnDef<InvitationRow>[] = useMemo(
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
                        : row.original.expires_at,
            },
            ...(can.create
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
        [can.create, t],
    );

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
                        <Form
                            action={invitationsRoutes.store.url()}
                            method="post"
                            options={{ preserveScroll: true }}
                            className="max-w-xl space-y-4"
                            noValidate
                        >
                            {({ processing, errors }) => (
                                <FieldGroup className="gap-4">
                                    <Field
                                        data-invalid={
                                            errors.email ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="invite-email">
                                            {t('invitations.email')}
                                        </FieldLabel>
                                        <Input
                                            id="invite-email"
                                            name="email"
                                            type="email"
                                            required
                                            autoComplete="off"
                                        />
                                        <FieldError>{errors.email}</FieldError>
                                    </Field>

                                    {selectedRoles.map((role) => (
                                        <input
                                            key={role}
                                            type="hidden"
                                            name="roles[]"
                                            value={role}
                                        />
                                    ))}

                                    <div className="space-y-2">
                                        <p className="text-sm font-medium">
                                            {t('invitations.roles')}
                                        </p>
                                        <div className="flex flex-wrap gap-3">
                                            {roles.map((role) => (
                                                <label
                                                    key={role.id}
                                                    className="flex items-center gap-2 text-sm"
                                                >
                                                    <Checkbox
                                                        checked={selectedRoles.includes(
                                                            role.name,
                                                        )}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) => {
                                                            toggleRole(
                                                                role.name,
                                                                checked ===
                                                                    true,
                                                            );
                                                        }}
                                                    />
                                                    {role.name}
                                                </label>
                                            ))}
                                        </div>
                                        <FieldError>{errors.roles}</FieldError>
                                    </div>

                                    <Field>
                                        <FieldLabel>
                                            {t('invitations.scope')}
                                        </FieldLabel>
                                        <Select
                                            value={scopeKind}
                                            onValueChange={(value) => {
                                                setScopeKind(
                                                    value as
                                                        | 'organisation'
                                                        | 'company'
                                                        | 'product',
                                                );
                                                setCompanyId('');
                                                setProductId('');
                                            }}
                                        >
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="organisation">
                                                    {t(
                                                        'invitations.organisationWide',
                                                    )}
                                                </SelectItem>
                                                <SelectItem value="company">
                                                    {t('invitations.company')}
                                                </SelectItem>
                                                <SelectItem value="product">
                                                    {t('invitations.product')}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </Field>

                                    {scopeKind === 'company' ? (
                                        <>
                                            <input
                                                type="hidden"
                                                name="company_id"
                                                value={companyId}
                                            />
                                            <Select
                                                value={companyId}
                                                onValueChange={setCompanyId}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={t(
                                                            'invitations.company',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {companies.map(
                                                        (company) => (
                                                            <SelectItem
                                                                key={
                                                                    company.id
                                                                }
                                                                value={
                                                                    company.id
                                                                }
                                                            >
                                                                {company.name}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                            <FieldError>
                                                {errors.company_id}
                                            </FieldError>
                                        </>
                                    ) : null}

                                    {scopeKind === 'product' ? (
                                        <>
                                            <input
                                                type="hidden"
                                                name="product_id"
                                                value={productId}
                                            />
                                            <Select
                                                value={productId}
                                                onValueChange={setProductId}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={t(
                                                            'invitations.product',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {products.map((product) => (
                                                        <SelectItem
                                                            key={product.id}
                                                            value={product.id}
                                                        >
                                                            {product.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <FieldError>
                                                {errors.product_id}
                                            </FieldError>
                                        </>
                                    ) : null}

                                    <p className="sr-only">
                                        {organisation.name}
                                    </p>

                                    <Button
                                        type="submit"
                                        disabled={
                                            processing ||
                                            selectedRoles.length === 0
                                        }
                                        className="w-fit"
                                    >
                                        {t('invitations.send')}
                                    </Button>
                                </FieldGroup>
                            )}
                        </Form>
                    ) : null}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
