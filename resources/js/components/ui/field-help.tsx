import { CircleHelp } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';

export type FieldHelpProps = {
    /** Accessible name for the help control (for example “About the key name”). */
    label: string;
    /** The longer help copy shown when the control is opened. */
    children: ReactNode;
};

/**
 * Compact “?” help next to a field or section label. Use it when the explanation
 * would crowd the form as a permanent `FieldDescription`. Keep short required
 * hints and live errors as visible text.
 *
 * A popover, not a tooltip: it opens by tap, click, Enter or Space (a tooltip
 * cannot be opened on touch) and never opens on focus alone, so a drawer that
 * lands focus near it does not cover the form (same pattern as Instituta #588).
 */
export function FieldHelp({ label, children }: FieldHelpProps) {
    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    className="size-6 shrink-0 text-muted-foreground"
                    aria-label={label}
                >
                    <CircleHelp className="size-3.5" aria-hidden="true" />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                aria-label={label}
                collisionPadding={16}
                className="w-auto max-w-[min(20rem,calc(100vw-2rem))] text-sm text-balance"
            >
                {children}
            </PopoverContent>
        </Popover>
    );
}
