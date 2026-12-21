/**
 * Method rows for the shared step-up dialog. When the server offers more than
 * one method, each eligible method is a radio card with an icon, label and hint.
 */

import {
    Fingerprint,
    KeyRound,
    LifeBuoy,
    Shield,
    Smartphone,
} from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import {
    methodDescriptions,
    methodLabels,
} from '@/components/step-up-dialog-support';
import type { StepUpMethod } from '@/components/step-up-dialog-support';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';

const methodIcons = {
    passkey: Fingerprint,
    totp: Smartphone,
    password: KeyRound,
    password_and_totp: Shield,
    identity_provider: Shield,
    recovery_code: LifeBuoy,
} as const;

function MethodIcon({ method }: { method: StepUpMethod }) {
    const Icon = methodIcons[method];

    return <Icon aria-hidden="true" />;
}

function isStepUpMethod(value: string): value is StepUpMethod {
    return value in methodLabels;
}

/**
 * Radio cards for every method the server returned. Arrow keys move the
 * selection; Continue in the footer runs the selected method.
 */
export function StepUpMethodChoice({
    methods,
    method,
    disabled,
    onChoose,
}: {
    methods: readonly StepUpMethod[];
    method: StepUpMethod;
    disabled: boolean;
    onChoose: (method: StepUpMethod) => void;
}) {
    const { t } = useTranslation();
    const groupId = useId();

    return (
        <fieldset className="grid gap-2" disabled={disabled}>
            <legend className="sr-only">{t('stepUp.methodChoice')}</legend>
            <RadioGroup
                value={method}
                onValueChange={(value) => {
                    if (isStepUpMethod(value)) {
                        onChoose(value);
                    }
                }}
                onKeyDown={(event) => {
                    if (event.key !== 'Enter') {
                        return;
                    }

                    event.preventDefault();
                    event.currentTarget.closest('form')?.requestSubmit();
                }}
                disabled={disabled}
                className="grid gap-2"
            >
                {methods.map((option) => {
                    const optionId = `${groupId}-${option}`;

                    return (
                        <label
                            key={option}
                            htmlFor={optionId}
                            className="flex cursor-pointer items-start gap-3 rounded-md border border-input p-3 has-[[data-state=checked]]:border-primary has-[[data-state=checked]]:bg-accent"
                        >
                            <RadioGroupItem
                                id={optionId}
                                value={option}
                                className="mt-0.5"
                            />
                            <MethodIcon method={option} />
                            <span className="grid min-w-0 gap-0.5">
                                <span className="text-sm font-medium">
                                    {t(methodLabels[option])}
                                </span>
                                <span className="text-sm font-normal text-muted-foreground">
                                    {t(methodDescriptions[option])}
                                </span>
                            </span>
                        </label>
                    );
                })}
            </RadioGroup>
        </fieldset>
    );
}
