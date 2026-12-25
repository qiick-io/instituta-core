import { useTranslation } from 'react-i18next';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/** The answer a reviewer must give before a lesson can be recalled. */
export function LessonCheckChoice({
    id = 'lesson_check',
    label,
    value,
    onChange,
    error,
}: {
    /** Set it when a page asks about several lessons. */
    id?: string;
    /** Set it when one answer covers several lessons. */
    label?: string;
    value: boolean | null;
    onChange: (value: boolean) => void;
    error?: string;
}) {
    const { t } = useTranslation();

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={id}>
                {label ?? t('brain.proposals.lesson.removesCheck')} *
            </FieldLabel>
            <Select
                required
                value={value === null ? '' : String(value)}
                onValueChange={(selected) => onChange(selected === 'true')}
            >
                <SelectTrigger
                    id={id}
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? `${id}-error` : undefined}
                >
                    <SelectValue
                        placeholder={t('brain.proposals.lesson.chooseCheck')}
                    />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="false">
                        {t('brain.proposals.lesson.keepsChecks')}
                    </SelectItem>
                    <SelectItem value="true">
                        {t('brain.proposals.lesson.removesChecks')}
                    </SelectItem>
                </SelectContent>
            </Select>
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </Field>
    );
}
