import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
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
import invitationsRoutes from '@/routes/invitations';
import type { AdminRoleRef } from '@/types';

type ScopeOption = { id: string; name: string; company_id?: string };

/**
 * Create-invitation form: email, grantable roles, optional company or product scope.
 */
export function InvitationCreateForm({
    organisationName,
    roles,
    companies,
    products,
}: {
    organisationName: string;
    roles: AdminRoleRef[];
    companies: ScopeOption[];
    products: ScopeOption[];
}) {
    const { t } = useTranslation();
    // Never a role with more rights by default: without Reader the person has to choose.
    const [selectedRoles, setSelectedRoles] = useState<string[]>(
        roles
            .filter((role) => role.name === 'reader')
            .map((role) => role.name),
    );
    const [scopeKind, setScopeKind] = useState<
        'organisation' | 'company' | 'product'
    >('organisation');
    const [companyId, setCompanyId] = useState<string>('');
    const [productId, setProductId] = useState<string>('');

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

    return (
        <Form
            action={invitationsRoutes.store.url()}
            method="post"
            options={{ preserveScroll: true }}
            className="max-w-xl space-y-4"
            noValidate
        >
            {({ processing, errors }) => (
                <FieldGroup className="gap-4">
                    <Field data-invalid={errors.email ? true : undefined}>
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
                                        onCheckedChange={(checked) => {
                                            toggleRole(
                                                role.name,
                                                checked === true,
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
                        <FieldLabel>{t('invitations.scope')}</FieldLabel>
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
                            <SelectTrigger
 aria-label={t('invitations.scope')}>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="organisation">
                                    {t('invitations.organisationWide')}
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
                                <SelectTrigger
 aria-label={t('invitations.company')}>
                                    <SelectValue
                                        placeholder={t('invitations.company')}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {companies.map((company) => (
                                        <SelectItem
                                            key={company.id}
                                            value={company.id}
                                        >
                                            {company.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <FieldError>{errors.company_id}</FieldError>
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
                                <SelectTrigger
 aria-label={t('invitations.product')}>
                                    <SelectValue
                                        placeholder={t('invitations.product')}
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
                            <FieldError>{errors.product_id}</FieldError>
                        </>
                    ) : null}

                    <p className="sr-only">{organisationName}</p>

                    <Button
                        type="submit"
                        disabled={processing || selectedRoles.length === 0}
                        className="w-fit"
                    >
                        {t('invitations.send')}
                    </Button>
                </FieldGroup>
            )}
        </Form>
    );
}
