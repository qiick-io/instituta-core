import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import BrainAreasController from '@/actions/App/Http/Controllers/Brain/BrainAreasController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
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
import { useAreaLabel } from '@/hooks/use-area-label';
import { STRING_LIMITS } from '@/lib/string-limits';

type ManageableArea = { key: string; name: string | null };

export type ManageableAreas = {
    /** The organisation the form was opened for. The server refuses any other. */
    organisation_id: string;
    areas: ManageableArea[];
};

/** No area has this key: a real one never starts with a colon. */
const NEW_AREA = ':new';

/** Owners create an area before it has content, or rename one. The key and the content stay. */
export function ManageAreasDialog({ organisation_id, areas }: ManageableAreas) {
    const { t } = useTranslation();
    const areaLabel = useAreaLabel({});
    const [isOpen, setIsOpen] = useState(false);
    const form = useForm({ key: NEW_AREA, name: '' });
    const isNew = form.data.key === NEW_AREA;
    const labelOf = (area: ManageableArea) => area.name ?? areaLabel(area.key);

    const changeOpen = (open: boolean): void => {
        setIsOpen(open);
        form.reset();
        form.clearErrors();
    };

    const chooseArea = (key: string): void => {
        const area = areas.find((option) => option.key === key);
        form.setData({ key, name: area ? labelOf(area) : '' });
        form.clearErrors();
    };

    return (
        <Dialog open={isOpen} onOpenChange={changeOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    {t('dashboard.manageAreas.open')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('dashboard.manageAreas.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('dashboard.manageAreas.description')}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-6"
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((data) => ({
                            ...data,
                            organisation_id,
                        }));
                        form.submit(
                            isNew
                                ? BrainAreasController.store()
                                : BrainAreasController.update(),
                            {
                                preserveScroll: true,
                                onSuccess: () => changeOpen(false),
                            },
                        );
                    }}
                >
                    <FieldGroup className="gap-4">
                        <Field>
                            <FieldLabel htmlFor="manage_area_key">
                                {t('dashboard.colArea')}
                            </FieldLabel>
                            <Select
                                value={form.data.key}
                                onValueChange={chooseArea}
                            >
                                <SelectTrigger id="manage_area_key">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NEW_AREA}>
                                        {t('dashboard.manageAreas.new')}
                                    </SelectItem>
                                    {areas.map((area) => (
                                        <SelectItem
                                            key={area.key}
                                            value={area.key}
                                        >
                                            {labelOf(area)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field
                            data-invalid={form.errors.name ? true : undefined}
                        >
                            <FieldLabel htmlFor="manage_area_name">
                                {t('dashboard.manageAreas.name')}
                            </FieldLabel>
                            <Input
                                id="manage_area_name"
                                name="name"
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                required
                                maxLength={STRING_LIMITS.AREA_NAME}
                                autoComplete="off"
                                aria-invalid={
                                    form.errors.name ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.name
                                        ? 'manage-area-name-error manage-area-name-hint'
                                        : 'manage-area-name-hint'
                                }
                            />
                            <FieldDescription id="manage-area-name-hint">
                                {isNew
                                    ? t('dashboard.manageAreas.newHint')
                                    : t('dashboard.manageAreas.renameHint', {
                                          key: form.data.key,
                                      })}
                            </FieldDescription>
                            <FieldError id="manage-area-name-error">
                                {form.errors.name ?? form.errors.key}
                            </FieldError>
                        </Field>
                    </FieldGroup>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => changeOpen(false)}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {isNew
                                ? t('dashboard.manageAreas.create')
                                : t('dashboard.manageAreas.rename')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
