import { ChevronDownIcon } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { cn } from '@/lib/utils';

export type CollapsibleSectionProps = Omit<
    ComponentProps<typeof Collapsible>,
    'children'
> & {
    /** Translated trigger label; defaults to the localized "Advanced". */
    label?: string;
    /** Translated one-line summary of what the section holds, under the label. */
    hint?: string;
    children: ReactNode;
};

/**
 * One optional section of a form or detail view that the user opens on demand
 * ("Advanced", "More options"). It exists so no product reveals a section with
 * a plain button: the trigger always shows a chevron that turns when the
 * section opens, and Radix sets `aria-expanded` and `aria-controls` on it.
 *
 * The section grows the surrounding body, so inside a drawer or dialog only the
 * `DrawerBody` / `DialogBody` scrolls. Radix unmounts the content while it is
 * closed: keep the fields inside in the form's state (`useForm`), never as
 * uncontrolled inputs, or a closed section would drop their values on submit.
 *
 * Several sections where opening one closes the other use `Accordion` instead.
 */
export function CollapsibleSection({
    label,
    hint,
    className,
    children,
    ...rootProps
}: CollapsibleSectionProps) {
    const { t } = useTranslation();
    const labelId = useId();
    const hintId = useId();

    return (
        <Collapsible
            data-slot="collapsible-section"
            className={cn('border-y', className)}
            {...rootProps}
        >
            <CollapsibleTrigger
                aria-labelledby={labelId}
                aria-describedby={hint ? hintId : undefined}
                className="group/collapsible-section flex w-full items-start justify-between gap-4 rounded-md py-3 text-left outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:opacity-50"
            >
                <span className="grid gap-0.5">
                    <span id={labelId} className="text-sm font-medium">
                        {label ?? t('collapsibleSection.advanced')}
                    </span>
                    {hint ? (
                        <span
                            id={hintId}
                            className="text-sm text-muted-foreground"
                        >
                            {hint}
                        </span>
                    ) : null}
                </span>
                <ChevronDownIcon
                    aria-hidden="true"
                    className="pointer-events-none mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform duration-200 group-data-[state=open]/collapsible-section:rotate-180 motion-reduce:transition-none"
                />
            </CollapsibleTrigger>
            <CollapsibleContent className="motion-reduce:animate-none">
                <div className="grid gap-4 pb-4">{children}</div>
            </CollapsibleContent>
        </Collapsible>
    );
}
