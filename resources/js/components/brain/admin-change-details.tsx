import { useTranslation } from 'react-i18next';
import { appLocale } from '@/lib/format';

type Retention = { key: string; before: number | null; after: number };

/** The server's reading of one admin change. Only the fields of its kind are present. */
export type AdminChangeData = {
    email?: string;
    is_new_domain?: boolean;
    replaces_invitation?: boolean;
    roles?: string[];
    permissions?: string[];
    scope_type?: 'organisation' | 'company' | 'product';
    scope_name?: string | null;
    name?: string;
    roles_before?: string[];
    roles_after?: string[];
    group_roles?: string[];
    role?: string;
    permissions_before?: string[];
    permissions_after?: string[];
    permissions_added?: string[];
    permissions_removed?: string[];
    people_count?: number;
    is_instance_wide?: boolean;
    retention?: Retention[];
};

export type PurgePreviewData = {
    entries: number;
    is_at_least: boolean;
    before: string;
};

/** The access or the deletion that results from an admin change an agent prepared. */
export function AdminChangeDetails({
    kind,
    change,
    purge,
}: {
    kind: string;
    change: AdminChangeData;
    purge: PurgePreviewData | null;
}) {
    const { t } = useTranslation();
    const number = new Intl.NumberFormat(appLocale());
    const text = (key: string, options: Record<string, unknown> = {}): string =>
        t(`review.decisions.change.${key}`, options);
    const list = (values: string[] = []): string =>
        values.length > 0 ? values.join(', ') : text('none');
    const roles = (names: string[] = []): string =>
        list(names.map((name) => t(`roles.names.${name}`, name)));

    const rows: [label: string, value: string][] = [];
    const warnings: string[] = [];

    if (kind === 'invite_user') {
        rows.push(
            [text('email'), change.email ?? ''],
            [text('roles'), roles(change.roles)],
            [text('permissions'), list(change.permissions)],
            [text('access'), change.scope_name ?? text('wholeOrganisation')],
        );

        if (change.is_new_domain) {
            warnings.push(text('newDomain'));
        }

        if (change.replaces_invitation) {
            warnings.push(text('replacesInvitation'));
        }
    }

    if (kind === 'change_user_roles') {
        rows.push(
            [text('person'), `${change.name} (${change.email})`],
            [text('rolesBefore'), roles(change.roles_before)],
            [text('rolesAfter'), roles(change.roles_after)],
            [text('groupRoles'), roles(change.group_roles)],
            [text('permissionsAdded'), list(change.permissions_added)],
            [text('permissionsRemoved'), list(change.permissions_removed)],
        );
    }

    if (kind === 'change_role_permissions') {
        rows.push(
            [text('role'), change.role ?? ''],
            [text('permissionsBefore'), list(change.permissions_before)],
            [text('permissionsAfter'), list(change.permissions_after)],
            [text('permissionsAdded'), list(change.permissions_added)],
            [text('permissionsRemoved'), list(change.permissions_removed)],
            [text('people'), number.format(change.people_count ?? 0)],
        );

        if (change.is_instance_wide) {
            warnings.push(text('instanceWideRole'));
        }
    }

    if (kind === 'shorten_retention') {
        rows.push(
            ...(change.retention ?? []).map(
                ({ key, before, after }): [string, string] => [
                    text(`retention.${key}`),
                    text('fromTo', {
                        from:
                            before === null
                                ? text('noLimit')
                                : number.format(before),
                        to: number.format(after),
                    }),
                ],
            ),
        );
        warnings.push(
            purge === null
                ? text('purgeUnknown')
                : text(purge.is_at_least ? 'purgeAtLeast' : 'purge', {
                      entries: number.format(purge.entries),
                      date: new Intl.DateTimeFormat(appLocale(), {
                          dateStyle: 'long',
                          timeZone: 'UTC',
                      }).format(new Date(purge.before)),
                  }),
            text('retentionEffect'),
        );
    }

    return (
        <div className="space-y-3 text-sm">
            <dl className="grid gap-x-4 gap-y-2 sm:grid-cols-[12rem_1fr]">
                {rows.map(([label, value]) => (
                    <div key={label} className="contents">
                        <dt className="text-muted-foreground">{label}</dt>
                        <dd className="min-w-0 break-words">{value}</dd>
                    </div>
                ))}
            </dl>
            {warnings.map((warning) => (
                <p key={warning} className="font-medium">
                    {warning}
                </p>
            ))}
        </div>
    );
}
