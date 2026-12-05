import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { isTimePickerValue } from '../../lib/date-picker';

type TimePickerProps = {
    label: string;
    /** Editable 24-hour wall time. The empty string clears the field. */
    value: string;
    /** Receives the draft as typed. Submit only when the field is valid. */
    onChange: (value: string) => void;
    name?: string;
    disabled?: boolean;
    required?: boolean;
    error?: string;
};

/** Enter a wall-clock time to the minute with the app's labels and validation. */
export function TimePicker({
    label,
    value,
    onChange,
    name,
    disabled,
    required,
    error,
}: TimePickerProps) {
    const { t } = useTranslation();
    const inputId = useId();
    const [isValidationVisible, setIsValidationVisible] = useState(false);
    const example = '14:30';
    const hintId = `${inputId}-hint`;
    const errorId = `${inputId}-error`;
    let validationError = '';

    if (value === '' && required) {
        validationError = t('datePicker.required');
    } else if (value !== '' && !isTimePickerValue(value)) {
        validationError = t('datePicker.timeFormatError', { example });
    }

    const visibleError = error || (isValidationVisible ? validationError : '');

    return (
        <Field data-invalid={visibleError ? true : undefined}>
            <FieldLabel htmlFor={inputId}>
                {label}
                {required && <span aria-hidden="true">{' *'}</span>}
            </FieldLabel>
            <Input
                id={inputId}
                type="text"
                name={name}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                onBlur={() => setIsValidationVisible(Boolean(validationError))}
                onInvalid={() => setIsValidationVisible(true)}
                autoComplete="off"
                placeholder={example}
                maxLength={5}
                disabled={disabled}
                required={required}
                aria-invalid={visibleError ? true : undefined}
                aria-describedby={
                    visibleError ? `${hintId} ${errorId}` : hintId
                }
                ref={(input) => input?.setCustomValidity(validationError)}
                className="forced-colors:focus-visible:outline"
            />
            <FieldDescription id={hintId} className="sr-only">
                {t('datePicker.timeFormat', { example })}
            </FieldDescription>
            <FieldError id={errorId}>{visibleError}</FieldError>
        </Field>
    );
}
