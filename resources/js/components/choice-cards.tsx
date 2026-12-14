import { useId } from 'react';
import { FieldHelp } from '@/components/ui/field-help';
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
};

/**
 * Labelled radio choice cards with an optional one-line description per option
 * and compact (?) help beside the legend (Add source Review, visibility pickers).
 */
export function ChoiceCards({
    label,
    choices,
    value,
    onChange,
    help,
    disabled = false,
}: ChoiceCardsProps) {
    const groupId = useId();

    return (
        <fieldset className="space-y-2" disabled={disabled}>
            <legend
                className="flex items-center gap-1 text-sm font-medium"
                id={groupId}
            >
                <span>{label}</span>
                {help ? (
                    <FieldHelp label={help.label}>{help.text}</FieldHelp>
                ) : null}
            </legend>
            <RadioGroup
                aria-labelledby={groupId}
                value={value}
                onValueChange={onChange}
                disabled={disabled}
            >
                {choices.map((choice) => {
                    const choiceId = `${groupId}-${choice.value}`;

                    return (
                        <label
                            className="flex min-h-8 cursor-pointer items-start gap-3 rounded-md border p-3 has-data-[state=checked]:border-ring"
                            key={choice.value}
                        >
                            <RadioGroupItem
                                value={choice.value}
                                className="mt-0.5"
                                aria-labelledby={`${choiceId}-label`}
                                aria-describedby={
                                    choice.description
                                        ? `${choiceId}-help`
                                        : undefined
                                }
                            />
                            <span className="grid gap-1">
                                <span
                                    className="text-sm font-medium"
                                    id={`${choiceId}-label`}
                                >
                                    {choice.label}
                                </span>
                                {choice.description ? (
                                    <span
                                        className="text-sm text-muted-foreground"
                                        id={`${choiceId}-help`}
                                    >
                                        {choice.description}
                                    </span>
                                ) : null}
                            </span>
                        </label>
                    );
                })}
            </RadioGroup>
        </fieldset>
    );
}
