/**
 * The graph's View menu (#593): colour and layout choices in one last-slot control of the filter
 * bar. The page owns the state so both choices stay in the query string.
 */
import { ChevronDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { GraphColourBy } from '@/components/brain/brain-graph-canvas';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

type Props = {
    colourBy: GraphColourBy;
    onColourByChange: (colourBy: GraphColourBy) => void;
    isGrouped: boolean;
    isDisabled?: boolean;
    onGroupedChange: (isGrouped: boolean) => void;
};

/** Selects the graph's colour mode and layout from one menu. */
export function GraphViewMenu({
    colourBy,
    onColourByChange,
    isGrouped,
    isDisabled = false,
    onGroupedChange,
}: Props) {
    const { t } = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    aria-label={t('common.view')}
                    aria-disabled={isDisabled || undefined}
                >
                    {t('common.view')}
                    <ChevronDown
                        className="size-4 opacity-50"
                        aria-hidden="true"
                    />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-56">
                <DropdownMenuLabel>
                    {t('brain.graph.colourLabel')}
                </DropdownMenuLabel>
                <DropdownMenuRadioGroup
                    value={colourBy}
                    onValueChange={(value) => {
                        if (value === 'area' || value === 'freshness') {
                            onColourByChange(value);
                        }
                    }}
                >
                    <DropdownMenuRadioItem value="area">
                        {t('brain.graph.colourAreaHint')}
                    </DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="freshness">
                        {t('brain.graph.colourFreshnessHint')}
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>
                <DropdownMenuSeparator />
                <DropdownMenuLabel>
                    {t('brain.graph.layoutLabel')}
                </DropdownMenuLabel>
                <DropdownMenuRadioGroup
                    value={isGrouped ? 'constellations' : 'free'}
                    onValueChange={(value) =>
                        onGroupedChange(value === 'constellations')
                    }
                >
                    <DropdownMenuRadioItem value="free">
                        {t('brain.graph.layoutFreeHint')}
                    </DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="constellations">
                        {t('brain.graph.constellationsHint')}
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
