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
    value,
    onChange,
    error,
}: {
    value: boolean | null;
    onChange: (value: boolean | null) => void;
    error?: string;
}) {
    const { t } = useTranslation();

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor="lesson_check">
                {t('brain.proposals.lesson.removesCheck')} *
            </FieldLabel>
            <Select
                required
                value={value === null ? '' : String(value)}
                onValueChange={(selected) => onChange(selected === 'true')}
            >
                <SelectTrigger
                    id="lesson_check"
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? 'lesson-check-error' : undefined}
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
            <FieldError id="lesson-check-error">{error}</FieldError>
        </Field>
    );
}
