import { useHttp } from '@inertiajs/react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import ClientsController from '@/actions/App/Http/Controllers/Brain/ClientsController';
import ClientProductsController from '@/actions/App/Http/Controllers/Brain/ClientProductsController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { useSlugAutofill } from '@/hooks/use-slug-autofill';
import { STRING_LIMITS } from '@/lib/string-limits';
import type { SourceScopeOption } from './source-scope-picker';

const SLUG_LIMIT = 64;

/** Uses the client portal's session routes and validation while keeping the source draft open. */
export function SourceScopeCreateDialog({
    company,
    onClose,
    onCreated,
}: {
    company: SourceScopeOption | null;
    onClose: () => void;
    onCreated: (option: SourceScopeOption) => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    const { onOpenAutoFocus, onCloseAutoFocus } = useReturnFocus();
    const { suggestSlug, setHasEditedSlug } = useSlugAutofill({
        maximumLength: SLUG_LIMIT,
    });
    const form = useHttp<
        { name: string; slug: string },
        { id: string; name: string }
    >({
        name: '',
        slug: '',
    });
    const group = company ? 'brain.products' : 'brain.clients';

    const save = () => {
        form.clearErrors();
        void form
            .submit(
                company
                    ? ClientProductsController.store(company.id)
                    : ClientsController.store(),
                {
                    onSuccess: (record) => {
                        onCreated({
                            id: record.id,
                            type: company ? 'product' : 'company',
                            name: record.name,
                            company_id: company?.id ?? record.id,
                            company_name: company?.name ?? record.name,
                            company_kind: company?.company_kind ?? 'client',
                            can_create_product: true,
                        });
                        onClose();
                    },
                    onHttpException: () =>
                        form.setError(
                            'name',
                            t('brain.sources.scope.createFailed'),
                        ),
                    onNetworkError: () =>
                        form.setError(
                            'name',
                            t('brain.sources.scope.createFailed'),
                        ),
                },
            )
            .catch(() => {
                // Inertia exposes field errors and reports transport failures through the callbacks.
            });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent
                onOpenAutoFocus={onOpenAutoFocus}
                onCloseAutoFocus={onCloseAutoFocus}
            >
                <DialogHeader>
                    <DialogTitle>{t(`${group}.createTitle`)}</DialogTitle>
                    <DialogDescription>
                        {t(`${group}.createDescription`, {
                            client: company?.name,
                        })}
                    </DialogDescription>
                </DialogHeader>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        if (!form.processing) {
                            save();
                        }
                    }}
                >
                    <FieldGroup>
                        <Field
                            data-invalid={
                                Boolean(form.errors.name) || undefined
                            }
                        >
                            <FieldLabel htmlFor={`${id}-name`}>
                                {t(`${group}.fieldName`)}
                            </FieldLabel>
                            <Input
                                id={`${id}-name`}
                                required
                                maxLength={STRING_LIMITS.NAME}
                                value={form.data.name}
                                disabled={form.processing}
                                aria-invalid={Boolean(form.errors.name)}
                                aria-describedby={
                                    form.errors.name
                                        ? `${id}-name-error`
                                        : undefined
                                }
                                onChange={(event) => {
                                    const name = event.target.value;
                                    form.setData((current) => ({
                                        name,
                                        slug: suggestSlug(name) ?? current.slug,
                                    }));
                                }}
                            />
                            <FieldError id={`${id}-name-error`}>
                                {form.errors.name}
                            </FieldError>
                        </Field>
                        <Field
                            data-invalid={
                                Boolean(form.errors.slug) || undefined
                            }
                        >
                            <FieldLabel htmlFor={`${id}-slug`}>
                                {t(`${group}.fieldSlug`)}
                            </FieldLabel>
                            <Input
                                id={`${id}-slug`}
                                required
                                maxLength={SLUG_LIMIT}
                                autoCapitalize="none"
                                spellCheck={false}
                                value={form.data.slug}
                                disabled={form.processing}
                                aria-invalid={Boolean(form.errors.slug)}
                                aria-describedby={
                                    form.errors.slug
                                        ? `${id}-slug-error`
                                        : undefined
                                }
                                onChange={(event) => {
                                    setHasEditedSlug(true);
                                    form.setData('slug', event.target.value);
                                }}
                            />
                            <FieldError id={`${id}-slug-error`}>
                                {form.errors.slug}
                            </FieldError>
                        </Field>
                    </FieldGroup>
                    <DialogFooter className="mt-4">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={onClose}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t(`${group}.saveCreate`)}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
