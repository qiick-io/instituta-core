import { Plus } from 'lucide-react';
import type { InertiaFormProps } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CollapsibleSection } from '@/components/collapsible-section';
import type { SourceReview } from './source-onboarding-fields';
import { SourceScopeCreateDialog } from './source-scope-create-dialog';
import {
    SourceScopePicker,
    sourceScopeLabel,
    type SourceScopeOption,
    type SourceScopeOptions,
} from './source-scope-picker';

export function SourceReviewScope({
    form,
    picker,
    created,
    onCreate,
}: {
    form: InertiaFormProps<SourceReview>;
    picker: SourceScopeOptions;
    created: SourceScopeOption[];
    onCreate: (option: SourceScopeOption) => void;
}) {
    const { t } = useTranslation();
    const [create, setCreate] = useState<{
        company: SourceScopeOption | null;
    } | null>(null);
    const options = [
        ...picker.options,
        ...created.filter(
            (option) =>
                !picker.options.some((existing) => option.id === existing.id),
        ),
    ];
    const selected = options.find((option) => option.id === form.data.scope_id);
    const company = selected?.can_create_product
        ? options.find((option) => option.id === selected.company_id)
        : undefined;
    const choose = (option: SourceScopeOption) => {
        form.setData((data) => ({
            ...data,
            scope_id: option.id,
            scope_type: option.type,
            is_shared: option.type === 'company' && data.is_shared,
        }));
        form.clearErrors('scope_id', 'scope_type');
    };

    return (
        <section className="@container mb-6 grid gap-3">
            {selected ? (
                <p className="text-sm" aria-live="polite">
                    {t('brain.sources.scope.linkedTo', {
                        destination: sourceScopeLabel(
                            picker.organisation,
                            selected,
                        ),
                    })}
                </p>
            ) : null}
            <SourceScopePicker
                organisation={picker.organisation}
                options={options}
                value={form.data.scope_id}
                onChange={choose}
                error={form.errors.scope_id ?? form.errors.scope_type}
                disabled={form.processing}
            />
            <div
                className={
                    picker.can_create_client && company
                        ? 'grid gap-2 @sm:grid-cols-2'
                        : 'grid gap-2'
                }
            >
                {picker.can_create_client ? (
                    <Button
                        type="button"
                        variant="primary-outline"
                        className="h-auto min-h-control whitespace-normal"
                        disabled={form.processing}
                        onClick={() => setCreate({ company: null })}
                    >
                        <Plus aria-hidden="true" />
                        {t('brain.clients.createTitle')}
                    </Button>
                ) : null}
                {company ? (
                    <Button
                        type="button"
                        variant="primary-outline"
                        className="h-auto min-h-control whitespace-normal"
                        disabled={form.processing}
                        onClick={() => setCreate({ company })}
                    >
                        <Plus aria-hidden="true" />
                        {t('brain.products.createTitle')}
                    </Button>
                ) : null}
            </div>
            <CollapsibleSection label={t('brain.sources.scope.guidanceTitle')}>
                <p className="text-sm text-muted-foreground">
                    {t('brain.sources.scope.guidanceOwnCompany')}
                </p>
                <p className="text-sm text-muted-foreground">
                    {t('brain.sources.scope.guidanceAgency')}
                </p>
            </CollapsibleSection>
            {create ? (
                <SourceScopeCreateDialog
                    company={create.company}
                    onClose={() => setCreate(null)}
                    onCreated={(option) => {
                        onCreate(option);
                        choose(option);
                    }}
                />
            ) : null}
        </section>
    );
}
