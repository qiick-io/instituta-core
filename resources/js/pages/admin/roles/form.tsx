import { Head, router, useForm } from '@inertiajs/react';
import { useMemo, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import rolesRoutes from '@/routes/roles';
import type { AdminRoleRow, BreadcrumbItem, PermissionGroup } from '@/types';

/**
 * Create or edit a role and its permissions. Built-in roles render read-only
 * (`can_edit` false): PermissionSeeder owns their permissions.
 */
export default function AdminRoleForm({
    role,
    permissionGroups,
}: {
    role?: AdminRoleRow | null;
    permissionGroups: PermissionGroup[];
}) {
    const { t } = useTranslation();
    const isEdit = Boolean(role?.id);
    const isReadOnly = role ? !role.can_edit : false;

    const form = useForm({
        name: role?.name ?? '',
        permissions: role?.permissions ?? [],
    });
    const formElement = useRef<HTMLFormElement>(null);
    useFocusFirstInvalid(form.errors, {
        rootRef: formElement,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: form.processing,
        waitUntil: () =>
            document.querySelector('[role="alertdialog"]') === null,
    });

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('settingsNavigation.title'),
                href: editProfile(),
            },
            {
                title: t('settingsNavigation.items.roles'),
                href: rolesRoutes.index.url(),
            },
            {
                title: isEdit
                    ? t('roles.form.editTitle')
                    : t('roles.actions.newRole'),
                href: isEdit
                    ? rolesRoutes.edit.url(role!.id)
                    : rolesRoutes.create.url(),
            },
        ],
        [isEdit, role, t],
    );

    const leave = (): void => router.visit(rolesRoutes.index.url());

    const submit = (): void => {
        const opts = { preserveScroll: true };

        if (isEdit) {
            form.put(rolesRoutes.update.url(role!.id), opts);
        } else {
            form.post(rolesRoutes.store.url(), opts);
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={
                    isEdit
                        ? t('roles.form.editHead', { name: role?.name })
                        : t('roles.actions.newRole')
                }
            />

            <SettingsLayout wide>
                <div className="flex min-h-0 flex-1 flex-col gap-6">
                    <div>
                        <h1 className="text-xl font-semibold tracking-tight">
                            {isEdit
                                ? t('roles.form.editTitle')
                                : t('roles.actions.newRole')}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {isReadOnly
                                ? t('roles.form.readOnlyHint')
                                : t('common.requiredHint')}
                        </p>
                    </div>
                    <UnsavedChangesGuard
                        isDirty={!isReadOnly && form.isDirty}
                        onDiscard={() => form.reset()}
                    >
                        {(confirmLeave) => (
                            <form
                                ref={formElement}
                                className="flex w-full flex-col gap-6"
                                noValidate
                                onSubmit={(event) => {
                                    event.preventDefault();

                                    if (!isReadOnly) {
                                        submit();
                                    }
                                }}
                            >
                                <FieldGroup className="max-w-md">
                                    <Field
                                        data-invalid={
                                            form.errors.name ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="role_name">
                                            {t('common.name')} *
                                        </FieldLabel>
                                        <Input
                                            id="role_name"
                                            value={form.data.name}
                                            onChange={(event) =>
                                                form.setData(
                                                    'name',
                                                    event.target.value,
                                                )
                                            }
                                            required
                                            maxLength={100}
                                            disabled={isReadOnly}
                                            aria-invalid={Boolean(
                                                form.errors.name,
                                            )}
                                            aria-describedby={
                                                form.errors.name
                                                    ? 'role-name-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="role-name-error">
                                            {form.errors.name}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>

                                <div className="space-y-6">
                                    <h2 className="text-lg font-medium">
                                        {t('roles.form.adminPermissions')}
                                    </h2>
                                    {permissionGroups.map((group) => (
                                        <PermissionGroupFields
                                            key={group.section}
                                            group={group}
                                            chosen={form.data.permissions}
                                            isDisabled={isReadOnly}
                                            onChange={(permissions) =>
                                                form.setData(
                                                    'permissions',
                                                    permissions,
                                                )
                                            }
                                        />
                                    ))}
                                    <FieldError id="role-permissions-error">
                                        {form.errors.permissions}
                                    </FieldError>
                                </div>
                                <div className="sticky bottom-0 z-10 border-t bg-background py-3">
                                    {isReadOnly ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={leave}
                                        >
                                            {t('common.cancel')}
                                        </Button>
                                    ) : (
                                        <FormFooterActions
                                            primaryLabel={
                                                isEdit
                                                    ? t('roles.form.save')
                                                    : t('roles.form.create')
                                            }
                                            isProcessing={form.processing}
                                            onCancel={() => confirmLeave(leave)}
                                            data-test="role-form"
                                        />
                                    )}
                                </div>
                            </form>
                        )}
                    </UnsavedChangesGuard>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}

/** One group of permissions with a checkbox for all of them. */
function PermissionGroupFields({
    group,
    chosen,
    isDisabled,
    onChange,
}: {
    group: PermissionGroup;
    chosen: string[];
    isDisabled: boolean;
    onChange: (permissions: string[]) => void;
}) {
    const { t } = useTranslation();
    const chosenInGroup = group.permissions.filter((name) =>
        chosen.includes(name),
    );
    const areAllChosen =
        group.permissions.length > 0 &&
        chosenInGroup.length === group.permissions.length;

    const change = (names: string[], isChecked: boolean): void => {
        const others = chosen.filter((name) => !names.includes(name));
        onChange(isChecked ? [...others, ...names] : others);
    };

    return (
        <div className="rounded-xl border p-4">
            <FieldSet>
                <FieldLegend variant="label">{group.label}</FieldLegend>
                <FieldDescription className="font-mono text-xs">
                    {group.section}
                </FieldDescription>
                <Field orientation="horizontal">
                    <Checkbox
                        id={`section-${group.section}`}
                        checked={
                            areAllChosen ||
                            (chosenInGroup.length > 0 && 'indeterminate')
                        }
                        disabled={isDisabled}
                        onCheckedChange={(checked) =>
                            change(group.permissions, checked === true)
                        }
                    />
                    <FieldLabel htmlFor={`section-${group.section}`}>
                        {t('roles.form.allPermissions')}
                    </FieldLabel>
                </Field>
                <div className="grid gap-3 sm:grid-cols-2">
                    {group.permissions.map((name) => (
                        <Field key={name} orientation="horizontal">
                            <Checkbox
                                id={`permission-${name}`}
                                checked={chosen.includes(name)}
                                disabled={isDisabled}
                                onCheckedChange={(checked) =>
                                    change([name], checked === true)
                                }
                            />
                            <FieldLabel
                                htmlFor={`permission-${name}`}
                                className="font-normal"
                            >
                                {name}
                            </FieldLabel>
                        </Field>
                    ))}
                </div>
            </FieldSet>
        </div>
    );
}
