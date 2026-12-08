import { CheckIcon } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/utils';

export type StepperStep = {
    id: string;
    /** Translated, short ("Choose", "Connect", "Review"). */
    title: string;
    /** Translated one-line hint under the title. */
    description?: ReactNode;
};

export type StepperOrientation = 'horizontal' | 'vertical';

export type StepperSize = 'default' | 'small';

type StepState = 'finished' | 'current' | 'upcoming';

export type StepperProps = Omit<ComponentProps<'nav'>, 'children'> & {
    steps: StepperStep[];
    /** Zero-based index of the step the user is on. */
    currentStepIndex: number;
    /**
     * Called with the index of a step the user picks. Without it no step is a
     * button. Finished steps are always selectable, so the user can go back
     * and change what they entered; the flow keeps its own form state.
     */
    onStepSelect?: (stepIndex: number) => void;
    /**
     * Lets a flow open upcoming steps too (a step it already validated, or a
     * non-linear setup). Finished steps stay selectable whatever it returns.
     */
    canSelectStep?: (stepIndex: number) => boolean;
    orientation?: StepperOrientation;
    size?: StepperSize;
};

const SIZE_CLASSES: Record<
    StepperSize,
    { indicator: string; icon: string; title: string; connectorOffset: string }
> = {
    // 32px and 24px: the default and `sm` control scale.
    default: {
        indicator: 'size-8 text-sm',
        icon: 'size-4',
        title: 'text-sm',
        connectorOffset: 'top-4',
    },
    small: {
        indicator: 'size-6 text-xs',
        icon: 'size-3.5',
        title: 'text-xs',
        connectorOffset: 'top-3',
    },
};

const INDICATOR_STATE_CLASSES: Record<StepState, string> = {
    finished: 'border-primary bg-background text-primary',
    current: 'border-primary bg-primary text-primary-foreground',
    upcoming: 'border-border bg-background text-muted-foreground',
};

/**
 * Where the user is in a multi-step flow (a wizard, a first-run setup, an
 * import), shown in the flow's header: numbered circles joined by a line, a
 * check mark on finished steps, the current step filled, an optional
 * description per step.
 *
 * shadcn/ui ships no stepper and the community ones either add a runtime
 * dependency that owns the flow state or use tab semantics; this one only
 * reflects the flow the app drives. It is a `<nav>` around an `<ol>`, so
 * screen readers announce the step count and position; the current step
 * carries `aria-current="step"`, finished steps say "completed", and only
 * selectable steps are buttons, so the keyboard never stops on a step it
 * cannot open.
 *
 * Horizontal steps share the width and wrap their titles, so three or four
 * short steps fit a 390px drawer; use `orientation="vertical"` for more steps
 * or long descriptions in a narrow container.
 */
export function Stepper({
    steps,
    currentStepIndex,
    onStepSelect,
    canSelectStep,
    orientation = 'horizontal',
    size = 'default',
    className,
    'aria-label': ariaLabel,
    ...navProps
}: StepperProps) {
    const { t } = useTranslation();
    const isVertical = orientation === 'vertical';
    const sizeClasses = SIZE_CLASSES[size];

    return (
        <nav
            data-slot="stepper"
            data-orientation={orientation}
            aria-label={ariaLabel ?? t('stepper.label')}
            className={className}
            {...navProps}
        >
            <ol className={cn('flex', isVertical ? 'flex-col' : 'items-start')}>
                {steps.map((step, stepIndex) => {
                    const stepState: StepState =
                        stepIndex < currentStepIndex
                            ? 'finished'
                            : stepIndex === currentStepIndex
                              ? 'current'
                              : 'upcoming';
                    const isSelectable =
                        onStepSelect !== undefined &&
                        stepState !== 'current' &&
                        (stepState === 'finished' ||
                            (canSelectStep?.(stepIndex) ?? false));
                    const isLastStep = stepIndex === steps.length - 1;

                    const content = (
                        <>
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'relative z-10 flex shrink-0 items-center justify-center rounded-full border-2 font-medium tabular-nums transition-colors motion-reduce:transition-none',
                                    sizeClasses.indicator,
                                    INDICATOR_STATE_CLASSES[stepState],
                                )}
                            >
                                {stepState === 'finished' ? (
                                    <CheckIcon className={sizeClasses.icon} />
                                ) : (
                                    stepIndex + 1
                                )}
                            </span>
                            <span
                                className={cn(
                                    'grid min-w-0 gap-0.5',
                                    isVertical
                                        ? 'pb-6 text-left'
                                        : 'text-center',
                                    isVertical && isLastStep && 'pb-0',
                                )}
                            >
                                <span
                                    className={cn(
                                        'font-medium break-words',
                                        sizeClasses.title,
                                        isSelectable &&
                                            'group-hover/stepper-step:underline',
                                        stepState === 'upcoming'
                                            ? 'text-muted-foreground'
                                            : 'text-foreground',
                                    )}
                                >
                                    {step.title}
                                    {stepState === 'finished' ? (
                                        <span className="sr-only">
                                            {`, ${t('stepper.completed')}`}
                                        </span>
                                    ) : null}
                                </span>
                                {step.description ? (
                                    <span className="text-xs break-words text-muted-foreground">
                                        {step.description}
                                    </span>
                                ) : null}
                            </span>
                        </>
                    );
                    const contentClasses = cn(
                        'flex gap-2 rounded-md outline-none',
                        isVertical
                            ? 'items-start gap-3 text-left'
                            : 'w-full flex-col items-center px-1',
                    );

                    return (
                        <li
                            key={step.id}
                            aria-current={
                                stepState === 'current' ? 'step' : undefined
                            }
                            data-state={stepState}
                            className={cn(
                                'relative min-w-0',
                                !isVertical && 'flex-1',
                            )}
                        >
                            {isLastStep ? null : (
                                <span
                                    aria-hidden="true"
                                    data-slot="stepper-connector"
                                    className={cn(
                                        'absolute transition-colors motion-reduce:transition-none',
                                        stepState === 'finished'
                                            ? 'bg-primary'
                                            : 'bg-border',
                                        isVertical
                                            ? cn(
                                                  'bottom-0 w-0.5 -translate-x-1/2',
                                                  size === 'small'
                                                      ? 'top-6 left-3'
                                                      : 'top-8 left-4',
                                              )
                                            : cn(
                                                  'left-1/2 h-0.5 w-full -translate-y-1/2',
                                                  sizeClasses.connectorOffset,
                                              ),
                                    )}
                                />
                            )}
                            {isSelectable ? (
                                <button
                                    type="button"
                                    onClick={() => onStepSelect(stepIndex)}
                                    className={cn(
                                        contentClasses,
                                        'group/stepper-step cursor-pointer focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                    )}
                                >
                                    {content}
                                </button>
                            ) : (
                                <div className={contentClasses}>{content}</div>
                            )}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
