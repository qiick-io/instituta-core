import { useId } from 'react';
import { FieldHelp } from '@/components/ui/field-help';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
    FieldLegend,
    FieldSet,
    FieldTitle,
} from '@/components/ui/field';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';

export type ChoiceCardOption = {
    value: string;
    label: string;
    description?: string;
};

type ChoiceCardsProps = {
    label: string;
    choices: ChoiceCardOption[];
    value: string;
    onChange: (choice: string) => void;
    help?: { label: string; text: string };
    disabled?: boolean;
    /** When true, marks the radio group invalid for assistive tech. */
    isInvalid?: boolean;
    /** Id of the live FieldError associated with this group. */
    errorId?: string;
};

/**
 * Labelled radio choice cards using the shared Field wrap-card composition.
 * Each option keeps its description inside the selectable card; optional (?)
 * help sits on the legend for longer guidance.
 */
export function ChoiceCards({
    label,
    choices,
    value,
    onChange,
    help,
    disabled = false,
    isInvalid = false,
    errorId,
}: ChoiceCardsProps) {
    const groupId = useId();

    return (
        <FieldSet disabled={disabled} className="gap-3">
            <FieldLegend
                variant="label"
                className="mb-0 flex items-center gap-1"
                id={groupId}
            >
                <span>{label}</span>
                {help ? (
                    <FieldHelp label={help.label}>{help.text}</FieldHelp>
                ) : null}
            </FieldLegend>
            <RadioGroup
                aria-labelledby={groupId}
                value={value}
                onValueChange={onChange}
                disabled={disabled}
                aria-invalid={isInvalid || undefined}
                aria-describedby={
                    isInvalid && errorId !== undefined ? errorId : undefined
                }
            >
                {choices.map((choice) => {
                    const choiceId = `${groupId}-${choice.value}`;
                    const descriptionId = `${choiceId}-help`;

                    return (
                        <FieldLabel
                            key={choice.value}
                            htmlFor={choiceId}
                            className="cursor-pointer"
                        >
                            <Field orientation="horizontal">
                                <RadioGroupItem
                                    id={choiceId}
                                    value={choice.value}
                                    aria-labelledby={`${choiceId}-label`}
                                    aria-describedby={
                                        [
                                            choice.description
                                                ? descriptionId
                                                : null,
                                            isInvalid && errorId !== undefined
                                                ? errorId
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' ') || undefined
                                    }
                                />
                                <FieldContent>
                                    <FieldTitle id={`${choiceId}-label`}>
                                        {choice.label}
                                    </FieldTitle>
                                    {choice.description ? (
                                        <FieldDescription id={descriptionId}>
                                            {choice.description}
                                        </FieldDescription>
                                    ) : null}
                                </FieldContent>
                            </Field>
                        </FieldLabel>
                    );
                })}
            </RadioGroup>
        </FieldSet>
    );
}
