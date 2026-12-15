import { useId, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { ScopeOptionLeading } from '@/components/brain/scope-option-leading';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';

export type SourceScopeOption = {
    id: string;
    type: 'organisation' | 'company' | 'product';
    name: string;
    company_id: string | null;
    company_name: string | null;
    company_kind: 'own' | 'client' | null;
    company_logo_url?: string | null;
    can_create_product: boolean;
};

export type SourceScopeOptions = {
    organisation: string;
    default_id: string;
    can_create_client: boolean;
    options: SourceScopeOption[];
};

export function sourceScopeLabel(
    organisation: string,
    option: SourceScopeOption,
) {
    return [
        organisation,
        option.company_name,
        option.type === 'product' ? option.name : null,
    ]
        .filter(Boolean)
        .join(' / ');
}

/** Source review and move both select a fully qualified destination. */
export function SourceScopePicker({
    organisation,
    options,
    value,
    onChange,
    error,
    disabled,
}: {
    organisation: string;
    options: SourceScopeOption[];
    value: string;
    onChange: (option: SourceScopeOption) => void;
    error?: string;
    disabled?: boolean;
}) {
    const { t } = useTranslation();
    const id = useId();
    const selected = options.find((option) => option.id === value);
    const companyId = selected?.company_id ?? selected?.id ?? '';
    const companies = new Map<
        string,
        {
            label: string;
            leading: ReactNode;
            name: string;
            logoUrl: string | null;
        }
    >();
    for (const option of options) {
        const companyOptionId = option.company_id ?? option.id;
        if (companies.has(companyOptionId)) {
            continue;
        }

        const name = option.company_name ?? organisation;
        const label =
            option.company_kind === 'own'
                ? t('brain.sources.scope.ownCompany', { name })
                : option.company_kind === 'client'
                  ? t('brain.sources.scope.clientCompany', { name })
                  : t('brain.sources.scope.organisation', { name });
        const kind =
            option.company_kind === null && option.type === 'organisation'
                ? 'organisation'
                : 'company';

        companies.set(companyOptionId, {
            label,
            name,
            logoUrl: option.company_logo_url ?? null,
            leading: (
                <ScopeOptionLeading
                    kind={kind}
                    scopeId={companyOptionId}
                    name={name}
                    logoUrl={option.company_logo_url}
                    testId="source-scope-leading"
                />
            ),
        });
    }
    const products = options.filter(
        (option) =>
            option.company_id === companyId && option.type === 'product',
    );
    const company = options.find(
        (option) => option.id === companyId && option.type === 'company',
    );
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className="grid gap-3">
            <Field data-invalid={Boolean(error) || undefined}>
                <FieldLabel htmlFor={id}>
                    {t('brain.sources.scope.companyField')}
                </FieldLabel>
                <Combobox
                    id={id}
                    value={companyId}
                    disabled={disabled}
                    placeholder={t('brain.sources.scope.chooseCompany')}
                    aria-invalid={Boolean(error)}
                    aria-describedby={errorId}
                    options={Array.from(companies, ([id, company]) => ({
                        value: id,
                        label: company.label,
                        leading: company.leading,
                    }))}
                    onValueChange={(selectedId) => {
                        const option =
                            options.find((row) => row.id === selectedId) ??
                            options.find(
                                (row) => row.company_id === selectedId,
                            );
                        if (option && selectedId !== companyId) {
                            onChange(option);
                        }
                    }}
                />
            </Field>
            {products.length > 0 ? (
                <Field>
                    <FieldLabel htmlFor={`${id}-product`}>
                        {t('brain.sources.scope.productField')}
                    </FieldLabel>
                    <Combobox
                        id={`${id}-product`}
                        value={value}
                        disabled={disabled}
                        placeholder={t('brain.sources.scope.chooseProduct')}
                        aria-describedby={errorId}
                        options={[
                            ...(company
                                ? [
                                      {
                                          value: company.id,
                                          label: t(
                                              'brain.sources.scope.allProducts',
                                          ),
                                      },
                                  ]
                                : []),
                            ...products.map((option) => ({
                                value: option.id,
                                label: option.name,
                            })),
                        ]}
                        onValueChange={(selectedId) => {
                            const option = options.find(
                                (row) => row.id === selectedId,
                            );
                            if (option) {
                                onChange(option);
                            }
                        }}
                    />
                </Field>
            ) : null}
            <FieldError id={errorId}>{error}</FieldError>
        </div>
    );
}
