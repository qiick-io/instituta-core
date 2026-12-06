import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/input-group';

type BrandColorFieldProps = {
    name: string;
    label: string;
    pickerLabel: string;
    value: string | null;
    swatch: string;
    fallback: string;
    error?: string;
    onChange: (value: string | null) => void;
};

/**
 * Gives the editable hex value and its native picker distinct accessible names.
 */
export function BrandColorField({
    name,
    label,
    pickerLabel,
    value,
    swatch,
    fallback,
    error,
    onChange,
}: BrandColorFieldProps) {
    const errorId = `${name}-error`;

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={name}>{label}</FieldLabel>
            <InputGroup className="max-w-[220px] bg-transparent has-[:focus-visible]:border-ring has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-offset-2 has-[:focus-visible]:ring-offset-background dark:border-white/25 dark:bg-transparent">
                <InputGroupAddon align="inline-start" className="pl-2">
                    <Input
                        type="color"
                        aria-label={pickerLabel}
                        className="h-7 w-7 shrink-0 cursor-pointer border-0 p-0 shadow-none focus-visible:ring-0 dark:bg-transparent [&::-webkit-color-swatch]:rounded-[3px] [&::-webkit-color-swatch]:border-0 [&::-webkit-color-swatch-wrapper]:p-0"
                        value={swatch}
                        onChange={(event) => onChange(event.target.value)}
                    />
                </InputGroupAddon>
                <InputGroupInput
                    id={name}
                    name={name}
                    value={value ?? ''}
                    onChange={(event) => onChange(event.target.value || null)}
                    className="font-mono"
                    placeholder={fallback}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? errorId : undefined}
                />
            </InputGroup>
            <FieldError id={errorId}>{error}</FieldError>
        </Field>
    );
}
