import { CircleHelp } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export type FieldHelpProps = {
    /** Accessible name for the help control (for example “About the key name”). */
    label: string;
    /** The longer help copy shown in the tooltip. */
    children: ReactNode;
};

/**
 * Compact “?” help next to a field or section label. Use it when the explanation
 * would crowd the form as a permanent `FieldDescription`. Keep short required
 * hints and live errors as visible text. Brings its own tooltip provider so a
 * product form does not have to wrap every instance.
 */
export function FieldHelp({ label, children }: FieldHelpProps) {
    return (
        <TooltipProvider>
            <Tooltip>
                <TooltipTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        className="size-6 shrink-0 text-muted-foreground"
                        aria-label={label}
                    >
                        <CircleHelp className="size-3.5" aria-hidden="true" />
                    </Button>
                </TooltipTrigger>
                <TooltipContent className="max-w-xs text-left text-balance">
                    {children}
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    );
}
